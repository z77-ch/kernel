/* upload.js — THE upload for the whole framework (owner 2026-10-08/09, canvas board
 * «Upload — Entwurf»). One component for the payment-import, the Drive, a logo field and
 * every import that follows: click opens the file dialog, dragging drops files anywhere on
 * the work area, each file shows its own progress and its own outcome.
 *
 * Rule 7 justification (as little JavaScript as possible): a plain file field cannot report
 * progress, cannot accept a drop, and cannot say per file what became of it. Without this
 * script the form stays a normal multipart form with a «Hochladen» button — the server
 * answers a redirect then, so the feature works, only without those three things. Nothing
 * here BUILDS a control: the zone is a `<label for>` over a real `<input type=file>`.
 *
 * The contract is written by `partials/upload` out of `Z77\Shared\Upload\UploadPolicy`, so
 * the client never carries a limit of its own:
 *
 *   form[data-upload="drop|cell|field"]   the component; `action` = the per-file endpoint
 *        data-upload-max="<bytes>"        per file, already capped to what PHP accepts
 *        data-upload-accept=".xml,image/*"
 *        data-upload-multiple             absent = exactly one file
 *        data-upload-conflict="ask|overwrite|skip|error"   the ENDPOINT's rule, per endpoint
 *        data-upload-image='{"width":3300,"height":2400,"opaque":true}'   an image target
 *                                         (`ImageHint`, optional) — also on a selected <option>
 *                                         of a target select in the form, which then wins
 *   input[type=checkbox][data-upload-image-adjust]   «each image adjusted»: a transparent
 *                                         picture into an opaque target is sent
 *   [data-upload-zone] [data-upload-list] [data-upload-summary] [data-upload-bar]
 *   [data-upload-count] [data-upload-closing] [data-upload-submit]
 *   [data-upload-label] [data-upload-running]   the `cell` button's label, and its «3 / 20»
 *
 * THE `cell` SHAPE RUNS ITS QUEUE IN A WINDOW (UPLOAD-DIALOG-001, owner 2026-11-17): twenty
 * PDFs dropped on «PDF hochladen» wrote twenty rows above the journal, pushed it below the fold
 * and stayed there. Now a run opens the backend's window (`_Z77.core.windows.openNode`, the same
 * one every record opens in — no second dialog), «PDF hochladen · 3 von 20» in its title bar,
 * the overall bar and the rows in its body. × or Esc closes it at any time: the uploads go on,
 * the button says «3 / 20» meanwhile, and a click on it while the run lasts shows the window
 * again instead of the file dialog. Nothing of the run stays in the page. `drop` and `field`
 * keep their rows under the zone — they already stand where the user looks (the Drive's modal).
 *
 * Per-file answer (JSON, one request per file):
 *   {status:"ok", name, message?, commands?} · {status:"conflict", name} ·
 *   {status:"error", name, message} — `commands` are handed to the fetch channel, so an
 *   endpoint can refresh a region or open a window when its queue is through.
 *
 * THREE AT A TIME: a browser allows about six connections per host, and real progress needs
 * one XHR per file (fetch() cannot report upload progress). Three leaves room for the page
 * itself and is three times faster than a strict queue on ten files; more would only make
 * every single bar slower without finishing earlier.
 */
window._Z77 = window._Z77 || {};

_Z77.upload = (function () {
    var PARALLEL = 3;

    var _meta  = document.querySelector('meta[name="csrf-token"]');
    var _csrf  = _meta ? _meta.getAttribute('content') : '';
    var _forms = [];

    /* A module may add FIELDS PER FILE that only it can produce — the Drive's poster frame
     * out of a video is the case this exists for (a canvas grab in the browser; the kernel
     * has no business knowing about videos). `data-upload-extra="<name>"` on the form picks
     * one; it answers an object of extra form fields, or a promise of one, and a rejection
     * is not fatal — the file goes up without them. */
    var _providers = {};

    /* A module may carry a file over ANOTHER WIRE than one multipart POST — the DMS chunked
     * upload (F3) for a file bigger than one request may be. `data-upload-transport="<name>"`
     * picks one, `data-upload-transport-config` hands it the server's numbers. A transport:
     *   accepts(file, config) → bool    takes THIS file? (no = the normal POST)
     *   max(config)           → bytes   its own cap for the files it takes, 0 = none
     *   send(file, ctx)       → Promise of the per-file answer the endpoint would have sent
     *                                   ({status, data, commands}); a rejection is the row's error
     * ctx = {config, overwrite, fields (the form's own), extra (the provider's), signal,
     *        onProgress(loaded, total)}. The rows, the conflict question, the commands at the
     * end of the run stay this component's — a transport only moves bytes. */
    var _transports = {};

    function _json(value) {
        if (!value) return {};
        try { return JSON.parse(value) || {}; } catch (e) { return {}; }
    }


    /**
     * A string in the page's language (ADR-056): the `_Z77.core.i18n` dictionary where the page
     * carries one, the German literal otherwise; `{$name}` placeholders filled from `params`.
     */
    function _tr(key, fallback, params) {
        var s = typeof _Z77 !== 'undefined' && _Z77.core && _Z77.core.i18n ? _Z77.core.i18n.t(key, fallback) : fallback;
        if (params) Object.keys(params).forEach(function (p) { s = s.split('{$' + p + '}').join(String(params[p])); });
        return s;
    }
    /** Has this file ended, whatever became of it? The ONE notion the run, its bar and its count share. */
    function _settled(item) {
        return ['checking', 'queued', 'running', 'asking'].indexOf(item.state) === -1;
    }
    function _bytes(n) {
        if (n >= 1024 * 1024) {
            var mb = n / (1024 * 1024);
            return (mb < 10 ? mb.toFixed(1) : Math.round(mb)) + ' MB';
        }
        return Math.max(1, Math.round(n / 1024)) + ' KB';
    }

    /* ── the image hint (UPLOAD-IMAGE-001, owner 2026-12-28) ────────────────
     *
     * An image target (the image tool's image type) tells the component its largest size and
     * whether it refuses transparency (JPEG). Before a picture is sent the browser reads its
     * HEADER — the first bytes only, no decoding: the pixel size in display orientation (a JPEG's
     * EXIF orientation 5–8 swaps it, as the server's pipeline turns it) and whether a PNG / WebP
     * has an alpha channel at all. Only such a picture into an opaque target is decoded, in tiles,
     * to look for a pixel that really is transparent (alpha below 254, the rule of `z77/imaging`
     * `Probe::isTransparent()` — many programs write an alpha channel opaque everywhere).
     * `createImageBitmap` takes the Blob itself: no `blob:` URL, so `img-src 'self'` holds.
     *
     * Whatever cannot be read (another format, a header past the first bytes, a picture too big
     * to decode here) is SENT unwarned: the endpoint re-reads every picture and decides. */
    var HEAD_BYTES   = 512 * 1024;
    var SCAN_PIXELS  = 50 * 1000 * 1000;   // above this the browser is not asked to decode
    var SCAN_TILE    = 512;

    function _head(file) {
        var part = file.slice(0, HEAD_BYTES);
        if (typeof part.arrayBuffer === 'function') return part.arrayBuffer();
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload  = function () { resolve(reader.result); };
            reader.onerror = function () { reject(reader.error); };
            reader.readAsArrayBuffer(part);
        });
    }

    function _ascii(view, at, length) {
        var out = '';
        for (var i = 0; i < length; i++) out += String.fromCharCode(view.getUint8(at + i));
        return out;
    }

    /**
     * Does the EXIF block of a JPEG (APP1 at `at`, `length` bytes) turn the picture by 90°? A
     * broken block is no turn — the size from the frame header still counts.
     */
    function _exifTurns(view, at, length) {
        try {
            if (length < 14 || _ascii(view, at, 6) !== 'Exif\0\0') return false;
            var tiff   = at + 6;
            var little = _ascii(view, tiff, 2) === 'II';
            var ifd    = tiff + view.getUint32(tiff + 4, little);
            var count  = view.getUint16(ifd, little);
            for (var i = 0; i < count; i++) {
                var entry = ifd + 2 + i * 12;
                if (view.getUint16(entry, little) === 0x0112) {
                    var turn = view.getUint16(entry + 8, little);
                    return turn >= 5 && turn <= 8;
                }
            }
        } catch (e) { /* past the bytes read */ }
        return false;
    }

    /**
     * Size and alpha channel from the container — the same reading as `z77/imaging`
     * `Internal\Container`, bounded by the bytes read: a length past them ends the walk (a
     * DataView read outside throws, which answers null = unknown).
     */
    function _probe(buffer) {
        var view = new DataView(buffer);
        try {
            if (view.getUint16(0) === 0xFFD8) {
                var at = 2, turned = false;
                while (at + 4 <= view.byteLength) {
                    if (view.getUint8(at) !== 0xFF) return null;
                    var code = view.getUint8(at + 1);
                    if (code === 0xFF) { at++; continue; }
                    if (code === 0xDA || code === 0xD9) return null;
                    if (code === 0x01 || (code >= 0xD0 && code <= 0xD7)) { at += 2; continue; }
                    var length = view.getUint16(at + 2);
                    if (length < 2) return null;
                    if (code === 0xE1 && !turned) turned = _exifTurns(view, at + 4, length - 2);
                    // A start of frame (C0–CF, not the tables C4 / C8 / CC): precision, height, width.
                    if (code >= 0xC0 && code <= 0xCF && code !== 0xC4 && code !== 0xC8 && code !== 0xCC) {
                        var h = view.getUint16(at + 5), w = view.getUint16(at + 7);
                        return { width: turned ? h : w, height: turned ? w : h, alpha: false };
                    }
                    at += 2 + length;
                }
                return null;
            }
            if (_ascii(view, 0, 8) === '\x89PNG\r\n\x1a\n') {
                var png = { width: view.getUint32(16), height: view.getUint32(20), alpha: [4, 6].indexOf(view.getUint8(25)) !== -1 };
                for (var chunk = 8; !png.alpha && chunk + 8 <= view.byteLength; chunk += 12 + view.getUint32(chunk)) {
                    var name = _ascii(view, chunk + 4, 4);
                    if (name === 'IDAT' || name === 'IEND') break;
                    if (name === 'tRNS') png.alpha = true;
                }
                return png;
            }
            if (_ascii(view, 0, 4) === 'RIFF' && _ascii(view, 8, 4) === 'WEBP') {
                var kind = _ascii(view, 12, 4);
                if (kind === 'VP8X') {
                    return {
                        width:  1 + (view.getUint8(24) | view.getUint8(25) << 8 | view.getUint8(26) << 16),
                        height: 1 + (view.getUint8(27) | view.getUint8(28) << 8 | view.getUint8(29) << 16),
                        alpha:  (view.getUint8(20) & 0x10) !== 0
                    };
                }
                if (kind === 'VP8L') {
                    var bits = view.getUint32(21, true);
                    return { width: 1 + (bits & 0x3FFF), height: 1 + ((bits >>> 14) & 0x3FFF), alpha: (view.getUint8(24) & 0x10) !== 0 };
                }
                if (kind === 'VP8 ') {
                    return { width: view.getUint16(26, true) & 0x3FFF, height: view.getUint16(28, true) & 0x3FFF, alpha: false };
                }
            }
        } catch (e) { /* a length past the bytes read */ }
        return null;
    }

    /** Is one pixel really transparent (alpha below 254)? true / false, or null = not readable here. */
    function _seeThrough(file, size) {
        if (typeof createImageBitmap !== 'function' || size.width * size.height > SCAN_PIXELS) return Promise.resolve(null);
        return createImageBitmap(file, { premultiplyAlpha: 'none', colorSpaceConversion: 'none' }).then(function (bitmap) {
            try {
                var canvas = document.createElement('canvas');
                canvas.width  = SCAN_TILE;
                canvas.height = SCAN_TILE;
                var ctx = canvas.getContext('2d', { willReadFrequently: true });
                if (!ctx) return null;
                for (var y = 0; y < bitmap.height; y += SCAN_TILE) {
                    for (var x = 0; x < bitmap.width; x += SCAN_TILE) {
                        var w = Math.min(SCAN_TILE, bitmap.width - x), h = Math.min(SCAN_TILE, bitmap.height - y);
                        ctx.clearRect(0, 0, w, h);
                        ctx.drawImage(bitmap, x, y, w, h, 0, 0, w, h);
                        var px = ctx.getImageData(0, 0, w, h).data;
                        for (var i = 3; i < px.length; i += 4) { if (px[i] < 254) return true; }
                    }
                }
                return false;
            } finally {
                if (bitmap.close) bitmap.close();
            }
        }).catch(function () { return null; });
    }

    /* ── one component ──────────────────────────────────────────────────── */

    function Uploader(form) {
        this.form     = form;
        this.shape    = form.getAttribute('data-upload') || 'drop';
        this.max      = parseInt(form.getAttribute('data-upload-max'), 10) || 0;
        this.accept   = (form.getAttribute('data-upload-accept') || '').split(',')
                            .map(function (s) { return s.trim().toLowerCase(); })
                            .filter(function (s) { return s !== ''; });
        this.multiple = form.hasAttribute('data-upload-multiple');
        this.conflict = form.getAttribute('data-upload-conflict') || 'ask';
        this.maxPer   = _json(form.getAttribute('data-upload-max-per'));
        this.extra    = form.getAttribute('data-upload-extra') || '';
        this.transport       = form.getAttribute('data-upload-transport') || '';
        this.transportConfig = _json(form.getAttribute('data-upload-transport-config'));
        this.input    = form.querySelector('input[type=file]');
        this.list     = form.querySelector('[data-upload-list]');
        this.summary  = form.querySelector('[data-upload-summary]');
        this.bar      = form.querySelector('[data-upload-bar]');
        this.count    = form.querySelector('[data-upload-count]');
        this.badge    = form.querySelector('[data-upload-running]');
        this.closing  = form.querySelector('[data-upload-closing]');
        this.items    = [];     // every row listed
        this.run      = [];     // the rows of the current run — what the bar, the count and `done()` judge
        this.running  = 0;
        this.commands = [];
        this.announced = false;  // the run's summary flash is out — `done()` is reached twice
        this.panel    = null;   // the `cell` shape's queue: list + summary, shown in a window
        this.heading  = null;   // that window's title: the button's label · «3 von 20»
        this.win      = null;   // the window while it is open
    }

    /** Is a file of this run still waiting, uploading or asking? */
    Uploader.prototype.pending = function () {
        return this.items.some(function (item) { return !_settled(item); });
    };

    /**
     * The `cell` shape's queue moves into a window of its own (UPLOAD-DIALOG-001): the summary on
     * top, the rows under it, and the count out of the summary into the title — the title bar
     * never scrolls away, the rows of twenty files do. Without core's windows (another host) the
     * queue simply stays in the form.
     */
    Uploader.prototype.toWindow = function () {
        if (!(_Z77.core && _Z77.core.windows && _Z77.core.windows.openNode)) return;
        var label = this.form.querySelector('[data-upload-label]');

        this.panel = document.createElement('div');
        // The tokens live on the component's root: the queue takes a root of its own with it,
        // or the rows land outside every `--z77-up-*` and render unstyled.
        this.panel.className = 'z77-upload-queue';
        this.panel.appendChild(this.summary);
        this.panel.appendChild(this.list);

        this.heading = document.createElement('span');
        this.heading.appendChild(document.createTextNode((label ? label.textContent : '') + ' · '));
        if (this.count) this.heading.appendChild(this.count);
    };

    /** Shows the queue's window — or brings it to the front while it is open. */
    Uploader.prototype.show = function () {
        if (!this.panel) return;
        var windows = _Z77.core.windows;
        if (this.win && this.win.isConnected) { windows.front(this.win); this.win.focus(); return; }
        this.win = windows.openNode(this.panel, { title: this.heading, width: '40rem' });
    };

    /** A new run in the window starts empty: the rows of a finished one are read and gone. */
    Uploader.prototype.reset = function () {
        this.items.forEach(function (item) { if (item.row.el.parentNode) item.row.el.parentNode.removeChild(item.row.el); });
        this.items = [];
        if (this.bar) this.bar.style.width = '0%';
    };

    /** Does one file match `accept`? Extensions by name, types by the browser's guess. */
    Uploader.prototype.accepts = function (file) {
        if (this.accept.length === 0) return true;
        var name = (file.name || '').toLowerCase();
        var type = (file.type || '').toLowerCase();

        return this.accept.some(function (entry) {
            if (entry.charAt(0) === '.') return name.slice(-entry.length) === entry;
            if (entry.slice(-2) === '/*') return type.indexOf(entry.slice(0, -1)) === 0;
            return entry === type;
        });
    };

    /**
     * The client's own gate — a courtesy, not the decision: the same check runs on the
     * server (`UploadPolicy::check()`), which is what a request without this script meets.
     */
    Uploader.prototype.reject = function (file) {
        var limit = this.limitFor(file);
        if (!this.accepts(file))              return _tr('js.upload.notAllowed', 'nicht erlaubt ({$types})', { types: this.accept.join(', ') });
        if (limit > 0 && file.size > limit)   return _tr('js.upload.tooLarge', 'zu gross (max. {$max})', { max: _bytes(limit) });
        if (file.size === 0)                  return _tr('js.upload.empty', 'leere Datei');
        return null;
    };

    /**
     * The cap for ONE file: the general one, lowered by the first matching entry of
     * `data-upload-max-per` — the same resolution `UploadPolicy::maxBytesFor()` does, which
     * is why both read the same map (an image must also fit in the server's memory, a video
     * only through the wire). A file a transport takes is bounded by the transport's cap
     * instead of the one-request cap (`0` = none) — the per-kind entry still lowers it.
     */
    Uploader.prototype.limitFor = function (file) {
        var name    = (file.name || '').toLowerCase();
        var type    = (file.type || '').toLowerCase();
        var carrier = this.carrier(file);
        var base    = carrier ? (carrier.max(this.transportConfig) || 0) : this.max;
        var hit     = Object.keys(this.maxPer).filter(function (pattern) {
            var p = pattern.toLowerCase();
            if (p.charAt(0) === '.')  return name.slice(-p.length) === p;
            if (p.slice(-2) === '/*') return type !== '' && type.indexOf(p.slice(0, -1)) === 0;
            return p === type;
        })[0];

        return hit ? Math.min(base || Infinity, this.maxPer[hit]) : base;
    };

    /**
     * The image hint of the target the files go to NOW: a selected `<option data-upload-image>` of
     * the form's own target select wins over the form's own attribute — the Drive's folder select
     * names each folder's image type. Read per drop, so a changed target counts. null = no hint.
     */
    Uploader.prototype.imageHint = function () {
        var option = this.form.querySelector('select option[data-upload-image]:checked');
        var hint   = _json(option ? option.getAttribute('data-upload-image') : this.form.getAttribute('data-upload-image'));
        var width  = parseInt(hint.width, 10) || 0;
        var height = parseInt(hint.height, 10) || 0;
        var opaque = hint.opaque === true;
        var skip   = Array.isArray(hint.skip) ? hint.skip : [];

        return width || height || opaque ? { width: width, height: height, opaque: opaque, skip: skip } : null;
    };

    /**
     * Reads one picture against the hint before it may go (UPLOAD-IMAGE-001). Smaller than the
     * target: a warning in the row's message line, the picture still goes. Transparent into an
     * opaque target: refused in its row with the way out — unless the form's
     * `[data-upload-image-adjust]` switch is on (the person then picks PNG or WebP per image).
     * The row waits («wartet») meanwhile; a cancel while reading wins. A kind of `hint.skip` is not
     * read: the target takes it as it is, and it goes with the others.
     */
    Uploader.prototype.inspect = function (item, hint) {
        var self   = this;
        var adjust = this.form.querySelector('input[type=checkbox][data-upload-image-adjust]');
        var free   = !!(adjust && adjust.checked);
        if (hint.skip.indexOf(item.file.name.split('.').pop().toLowerCase()) !== -1) return;
        item.state = 'checking';

        _head(item.file)
            .then(function (buffer) {
                var size = _probe(buffer);
                if (!size) return null;
                var opaque = hint.opaque && size.alpha && !free;
                return (opaque ? _seeThrough(item.file, size) : Promise.resolve(false))
                    .then(function (transparent) { return { size: size, transparent: transparent === true }; });
            }, function () { return null; })
            .then(function (seen) {
                if (item.state !== 'checking') return;   // cancelled meanwhile
                if (seen && seen.transparent) {
                    var way = adjust && adjust.labels && adjust.labels[0] ? adjust.labels[0].textContent.replace(/\s+/g, ' ').trim() : '';
                    self.finish(item, 'error', _tr('js.upload.imageAlpha', 'Bild hat Transparenz, der Bildtyp verlangt JPG.')
                        + (way ? ' ' + _tr('js.upload.imageAlphaWay', 'Mit «{$switch}» PNG oder WebP wählen.', { 'switch': way }) : ''));
                    self.pump();
                    return;
                }
                var small = seen ? self.shortfall(seen.size, hint) : '';
                if (small) {
                    item.row.message.hidden = false;
                    item.row.message.textContent = small;
                    item.row.message.classList.add('z77-upload-row__message--warn');
                }
                item.state = 'queued';
                self.pump();
            })
            .catch(function () {
                // A fault of the reading is not the upload's: the picture goes, the server decides.
                if (item.state !== 'checking') return;
                item.state = 'queued';
                self.pump();
            });
    };

    /**
     * «2000 px, verlangt 3300 px» — smaller in EITHER direction than the target's largest size
     * (a crop of the target's aspect then cannot reach it). Both sizes asked: both named. '' = fits.
     */
    Uploader.prototype.shortfall = function (size, hint) {
        var narrow = hint.width > 0 && size.width < hint.width;
        var low    = hint.height > 0 && size.height < hint.height;
        if (!narrow && !low) return '';
        var have = hint.width > 0 && hint.height > 0 ? size.width + ' × ' + size.height : String(hint.width > 0 ? size.width : size.height);
        var want = hint.width > 0 && hint.height > 0 ? hint.width + ' × ' + hint.height : String(hint.width > 0 ? hint.width : hint.height);

        return _tr('js.upload.imageSmall', '{$have} px, verlangt {$want} px', { have: have, want: want });
    };

    /** The transport that takes this file, or null for the normal one-request POST. */
    Uploader.prototype.carrier = function (file) {
        var transport = _transports[this.transport];

        return transport && transport.accepts(file, this.transportConfig) ? transport : null;
    };

    Uploader.prototype.add = function (files) {
        var self = this;
        var list = Array.prototype.slice.call(files || []);
        if (list.length === 0) return;

        if (this.panel && !this.pending()) this.reset();

        if (!this.multiple) {
            list = list.slice(0, 1);
            this.items.forEach(function (item) { self.cancel(item); });
        }

        // The last run is announced: a new one begins with rows of its own (UPLOAD-RUN-001) — the
        // earlier rows stay listed and readable, they count for nothing any more. Files added while
        // a run lasts join it. Set AFTER the cancels above, whose `finish()` would otherwise
        // announce the previous run once more.
        if (this.announced) this.run = [];
        this.announced = false;
        if (this.closing) this.closing.hidden = true;

        // Before the refusals below: a run of refused files alone ends inside this call.
        this.list.hidden    = false;
        this.summary.hidden = false;
        this.form.classList.add('is-busy');
        this.form.classList.remove('is-done');

        var added = list.map(function (file) {
            var item = { file: file, state: 'queued', loaded: 0, xhr: null };
            item.row = self.row(item);
            self.items.push(item);
            self.run.push(item);
            self.list.appendChild(item.row.el);
            return item;
        });
        // Refusals only once every file of this drop is queued: a refused FIRST file would
        // otherwise settle the queue and announce the run before the others exist. An image
        // target reads each picture first (`inspect()`), the others go as they are.
        var hint = this.imageHint();
        added.forEach(function (item) {
            var why = self.reject(item.file);
            if (why) {
                self.finish(item, 'error', why);
            } else if (hint) {
                self.inspect(item, hint);
            }
        });

        this.show();
        this.pump();
        this.paint();
    };

    /** One row: name, outcome at the name, its own bar, cancel while it waits or runs. */
    Uploader.prototype.row = function (item) {
        var self = this;
        var el = document.createElement('li');
        el.className = 'z77-upload-row';

        var name = document.createElement('span');
        name.className = 'z77-upload-row__name';
        name.textContent = item.file.name;

        var status = document.createElement('span');
        status.className = 'z77-upload-row__status';

        var icon = document.createElement('span');
        icon.className = 'z77-upload-row__icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.hidden = true;

        var text = document.createElement('span');
        text.textContent = 'wartet';

        var cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'z77-upload-row__cancel';
        cancel.textContent = 'Abbrechen';
        cancel.addEventListener('click', function () { self.cancel(item); });

        status.appendChild(icon);
        status.appendChild(text);
        status.appendChild(cancel);

        var progress = document.createElement('span');
        progress.className = 'z77-upload-row__progress';
        var fill = document.createElement('span');
        fill.className = 'z77-upload-row__fill';
        progress.appendChild(fill);

        var message = document.createElement('span');
        message.className = 'z77-upload-row__message';
        message.hidden = true;

        el.appendChild(name);
        el.appendChild(status);
        el.appendChild(progress);
        el.appendChild(message);

        return { el: el, icon: icon, text: text, cancel: cancel, fill: fill, message: message };
    };

    /** Starts as many files as the parallel budget allows. */
    Uploader.prototype.pump = function () {
        var self = this;
        while (this.running < PARALLEL) {
            var next = this.items.filter(function (item) { return item.state === 'queued'; })[0];
            if (!next) break;
            this.send(next, !!next.overwrite);
        }
        if (this.running === 0) this.done();
        void self;
    };

    /**
     * Start one file. A module's field provider runs FIRST (it may have to decode a video
     * frame), and its failure is not the upload's: the file goes without the extras. A cancel
     * meanwhile gives the place in the queue free at once, as an XHR's abort does; what the
     * provider still answers is dropped (UPLOAD-CANCEL-001).
     */
    Uploader.prototype.send = function (item, overwrite) {
        var self     = this;
        var provider = _providers[this.extra];

        item.state = 'running';
        item.row.text.textContent = provider ? _tr('js.upload.preparing', 'wird vorbereitet') : '0 %';
        this.running++;

        if (!provider) { this.transmit(item, overwrite, null); return; }

        item.xhr = {
            abort: function () {
                self.running--;
                item.xhr = null;
                self.pump();
            }
        };
        Promise.resolve()
            .then(function () { return provider(item.file, self.form); })
            .catch(function () { return null; })
            .then(function (fields) {
                if (item.state === 'cancelled') return;
                self.transmit(item, overwrite, fields);
            });
    };

    Uploader.prototype.transmit = function (item, overwrite, extraFields) {
        var self    = this;
        var carrier = this.carrier(item.file);
        if (carrier) { this.carry(item, overwrite, extraFields, carrier); return; }

        var data = new FormData();
        data.append(this.input.getAttribute('name') || 'files[]', item.file, item.file.name);
        if (overwrite) data.append('overwrite', '1');
        // Everything else the form carries travels with EVERY file: the Drive's target
        // folder, its «Original ausliefern» switch, the CSRF field.
        this.form.querySelectorAll('input[type=hidden], select, input[type=checkbox]:checked')
            .forEach(function (field) {
                if (field.name) data.append(field.name, field.value);
            });
        if (extraFields) {
            Object.keys(extraFields).forEach(function (name) {
                var value = extraFields[name];
                if (value === null || value === undefined) return;
                data.append(name, value, value instanceof Blob ? name : undefined);
            });
        }

        var xhr = new XMLHttpRequest();
        item.xhr = xhr;
        xhr.open('POST', this.form.getAttribute('action'), true);
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        if (_csrf) xhr.setRequestHeader('X-CSRF-Token', _csrf);

        xhr.upload.onprogress = function (e) {
            if (!e.lengthComputable) return;
            self.progress(item, e.loaded, e.total);
        };

        xhr.onload = function () {
            self.running--;
            item.xhr = null;
            var answer = null;
            try { answer = JSON.parse(xhr.responseText); } catch (e) { answer = null; }
            self.settle(item, xhr.status, answer);
        };

        xhr.onerror = function () {
            self.running--;
            item.xhr = null;
            self.finish(item, 'error', 'Verbindung unterbrochen');
            self.pump();
        };

        xhr.onabort = function () {
            self.running--;
            item.xhr = null;
            self.pump();
        };

        xhr.send(data);
    };

    /**
     * Hand the file to a module's transport (see `_transports`). It reports progress and
     * answers the same per-file envelope, so the row, the conflict question and the commands
     * work exactly as for one request. Cancelling aborts through `item.xhr` like an XHR.
     */
    Uploader.prototype.carry = function (item, overwrite, extraFields, carrier) {
        var self  = this;
        var ctrl  = typeof AbortController === 'function' ? new AbortController() : null;
        item.xhr  = { abort: function () { if (ctrl) ctrl.abort(); } };

        Promise.resolve()
            .then(function () {
                return carrier.send(item.file, {
                    config:     self.transportConfig,
                    overwrite:  !!overwrite,
                    fields:     self.fields(),
                    extra:      extraFields || {},
                    signal:     ctrl ? ctrl.signal : null,
                    onProgress: function (loaded, total) { self.progress(item, loaded, total); }
                });
            })
            .then(function (answer) {
                self.running--;
                item.xhr = null;
                if (item.state === 'cancelled') { self.pump(); return; }   // it answered all the same
                self.settle(item, 200, answer || null);
            }, function (error) {
                self.running--;
                item.xhr = null;
                if (item.state === 'cancelled') { self.pump(); return; }
                self.finish(item, 'error', (error && error.message) || _tr('js.upload.connectionLost', 'Verbindung unterbrochen'));
                self.pump();
            });
    };

    /** The form's own fields as one object — what a transport sends along. */
    Uploader.prototype.fields = function () {
        var out = {};
        this.form.querySelectorAll('input[type=hidden], select, input[type=checkbox]:checked')
            .forEach(function (field) {
                if (field.name) out[field.name] = field.value;
            });
        return out;
    };

    Uploader.prototype.progress = function (item, loaded, total) {
        item.loaded = loaded;
        var percent = total > 0 ? Math.round(loaded / total * 100) : 0;
        item.row.fill.style.width = percent + '%';
        item.row.text.textContent = percent + ' %';
        this.paint();
    };

    /**
     * One file's answer → its row. The house envelope (fetch.md «envelope structure»):
     * `status` plus optional `data` / `flashes` / `messages` / `commands`. Two statuses are
     * this component's own, and the Drive has used them since 2026-07: `duplicate`
     * (identical bytes already there — nothing stored, not an error; its commands run at the end of
     * the run like a success's, and `data.reason` stands under the row when the existing file cannot be
     * used) and `conflict` (same name, other bytes — the endpoint's rule decides).
     */
    Uploader.prototype.settle = function (item, httpStatus, answer) {
        var self    = this;
        var data    = answer && answer.data ? answer.data : {};
        var message = data.message || (answer ? answer.message : '') || '';

        if (answer && (answer.flashes || answer.messages || answer.fields) && _Z77.core && _Z77.core.fetch) {
            // The row says what happened to THIS file; a flash the endpoint sent on top
            // is its own business — but commands wait for the end of the run.
            var passed = {};
            Object.keys(answer).forEach(function (key) { if (key !== 'commands') passed[key] = answer[key]; });
            _Z77.core.fetch.handleEnvelope(passed, self.form.getAttribute('action'));
        }

        if (httpStatus >= 400 || !answer) {
            this.finish(item, 'error', message || _tr('js.upload.serverError', 'Server-Fehler ({$status})', { status: httpStatus }));
        } else if (answer.status === 'conflict') {
            this.askOverwrite(item, { message: message });
        } else if (answer.status === 'error' || answer.status === 'validation') {
            // A refusal may still carry a region update (a ZIP whose other files got
            // through) — kept; at the end of a run with a refusal only `leavesRows()` ones run.
            this.keepCommands(answer.commands);
            this.finish(item, 'error', message || _tr('js.upload.notSaved', 'nicht gespeichert'));
        } else if (answer.status === 'duplicate') {
            item.identical = true;   // the closing line tells it from a name that was not overwritten
            if (typeof data.reason === 'string' && data.reason !== '') {
                item.row.message.textContent = data.reason;
                item.row.message.hidden = false;
            }
            this.keepCommands(answer.commands);   // the media picker takes the file that is there
            this.finish(item, 'skipped', message || _tr('js.upload.identical', 'identisch, schon vorhanden'));
        } else {
            // Commands BEFORE `finish()`: the last file's `finish()` reaches `done()`, which
            // runs the kept commands once — kept afterwards, this file's would be lost.
            this.keepCommands(answer.commands);
            this.finish(item, 'done', message || _tr('js.upload.done', 'hochgeladen'));
        }
        this.pump();
    };

    /**
     * Commands wait for the END of the run, deduplicated: ten files answering «reload» must
     * reload once, after the last one — not ten times, and not while nine uploads are still
     * in flight.
     */
    Uploader.prototype.keepCommands = function (commands) {
        var self = this;
        (commands || []).forEach(function (cmd) {
            var key = JSON.stringify(cmd);
            if (self.commands.every(function (c) { return JSON.stringify(c) !== key; })) {
                self.commands.push(cmd);
            }
        });
    };

    /**
     * A name that is already there. WHO decides is the endpoint's business
     * (`data-upload-conflict`): only `ask` puts the question to the user, and only on this
     * one row — the other files keep uploading meanwhile.
     */
    Uploader.prototype.askOverwrite = function (item, answer) {
        var self = this;
        if (this.conflict === 'overwrite') { this.send(item, true); return; }
        if (this.conflict === 'skip')      { this.finish(item, 'skipped', _tr('js.upload.skipped', 'übersprungen (vorhanden)')); return; }
        if (this.conflict === 'error')     { this.finish(item, 'error', answer.message || _tr('js.upload.nameTaken', 'Name ist vergeben')); return; }

        item.state = 'asking';
        var prompt = document.createElement('span');
        prompt.className = 'z77-upload-row__prompt';
        prompt.appendChild(document.createTextNode(_tr('js.upload.overwriteAsk', 'Name ist vergeben. Überschreiben?')));

        var yes = document.createElement('button');
        yes.type = 'button';
        yes.className = 'z77-upload-row__cancel';
        yes.textContent = _tr('js.upload.yes', 'Ja');
        var no = document.createElement('button');
        no.type = 'button';
        no.className = 'z77-upload-row__cancel';
        no.textContent = _tr('js.upload.no', 'Nein');

        yes.addEventListener('click', function () {
            prompt.remove();
            item.overwrite = true;
            item.state = 'queued';
            self.pump();
        });
        no.addEventListener('click', function () {
            prompt.remove();
            self.finish(item, 'skipped', _tr('js.upload.kept', 'behalten, nichts geändert'));
        });

        prompt.appendChild(yes);
        prompt.appendChild(no);
        item.row.el.appendChild(prompt);
        item.prompt = prompt;
        item.row.text.textContent = 'Frage';
        this.paint();
    };

    Uploader.prototype.cancel = function (item) {
        if (_settled(item)) return;
        if (item.xhr) { item.xhr.abort(); }
        if (item.prompt) { item.prompt.remove(); }   // its «Ja» would send the file after all
        this.finish(item, 'cancelled', 'abgebrochen');
    };

    /** The outcome lands AT the file name — one icon, one short reason. */
    Uploader.prototype.finish = function (item, state, message) {
        item.state = state;
        item.row.el.classList.add('z77-upload-row--' + state);
        item.row.cancel.hidden = true;
        item.row.fill.style.width = '100%';
        // A success shows what the endpoint said («1 Meldung importiert, 1 bereits vorhanden»),
        // else the translated «hochgeladen» — owner 2026-11-14: «fertig» told nothing.
        // A refusal shows only the short state at the name: its reason can be a sentence
        // (a ZIP's per-file list) and goes into the wrapping message line under the row —
        // in the one-line status it was cut off and widened the row (hand check 2026-12-12).
        var label = state === 'error' ? _tr('js.upload.notSaved', 'nicht gespeichert') : message;
        item.row.text.textContent = label;

        if (state === 'done' || state === 'error') {
            item.row.icon.hidden = false;
            item.row.icon.textContent = state === 'done' ? '✓' : '!';
        }
        if (state === 'error' && message && message !== label) {
            item.row.message.classList.remove('z77-upload-row__message--warn');
            item.row.message.hidden = false;
            item.row.message.textContent = message;
        }
        this.paint();
        if (this.running === 0) this.done();
    };

    /**
     * The run's own line: the overall bar plus «2 von 3», both over the rows of THIS run. A settled
     * file counts full in the bar, a cancelled one too (UPLOAD-RUN-001): the bar shows what is left
     * to wait for. A running one never more than its size — the bytes sent include the form around it.
     */
    Uploader.prototype.paint = function () {
        var files = this.run.length;
        var total = this.run.reduce(function (sum, item) { return sum + item.file.size; }, 0);
        var moved = this.run.reduce(function (sum, item) {
            return sum + (_settled(item) ? item.file.size : Math.min(item.loaded, item.file.size));
        }, 0);
        var settled = this.run.filter(_settled).length;

        // `total` is 0 for a run of empty files, all refused: through as well.
        if (this.bar)   this.bar.style.width = (settled === files ? 100 : Math.round(moved / (total || 1) * 100)) + '%';
        // «nicht schliessen» means the PAGE — in the window it would read as the window, which
        // may be closed: the run goes on behind it.
        if (this.count) this.count.textContent = _tr('js.upload.count', '{$done} von {$total}', { done: settled, total: files })
            + (settled < files && !this.panel ? _tr('js.upload.keepOpen', ' · nicht schliessen') : '');
        if (this.badge) this.badge.textContent = settled + ' / ' + files;
    };

    /**
     * What became of a run in which not every file got through or was refused: «Nichts Neues
     * hochgeladen: 1 schon vorhanden, 1 abgebrochen» (UPLOAD-RUN-001). '' = nothing to add: a plain
     * success is said by the flash and the rows, a refusal by its lasting flash and its row.
     */
    Uploader.prototype.outcome = function () {
        var run   = this.run;
        var count = function (test) { return run.filter(test).length; };
        var same  = count(function (i) { return i.state === 'skipped' && i.identical; });
        var kept  = count(function (i) { return i.state === 'skipped' && !i.identical; });
        var gone  = count(function (i) { return i.state === 'cancelled'; });
        if (same + kept + gone === 0) return '';

        var ok   = count(function (i) { return i.state === 'done'; });
        var bad  = count(function (i) { return i.state === 'error'; });
        var what = [];
        if (ok)   what.push(_tr('js.upload.closingDone', '{$count} hochgeladen', { count: ok }));
        if (same) what.push(_tr('js.upload.closingIdentical', '{$count} schon vorhanden', { count: same }));
        if (kept) what.push(_tr('js.upload.closingKept', '{$count} nicht überschrieben', { count: kept }));
        if (gone) what.push(_tr('js.upload.closingCancelled', '{$count} abgebrochen', { count: gone }));
        if (bad)  what.push(_tr('js.upload.closingNotSaved', '{$count} nicht gespeichert', { count: bad }));

        return ok ? what.join(', ') : _tr('js.upload.closingNothing', 'Nichts Neues hochgeladen: {$what}', { what: what.join(', ') });
    };

    /**
     * The run is through: the summary flash and the closing line beside the bar. They count, they
     * do not repeat the rows — the reason per file stands at its name, and a flash that lists four
     * messages is a wall. Judged by the rows of THIS run (UPLOAD-RUN-001): a file refused in an
     * earlier run of the same open form neither counts nor holds back this run's commands.
     */
    Uploader.prototype.done = function () {
        var pending = this.pending();
        // Both `finish()` and `pump()` reach here at the end of a run (the last file's
        // `settle()` calls them in turn) — the summary goes out once (hand check 2026-12-12).
        if (pending || this.items.length === 0 || this.announced) return;
        this.announced = true;

        this.form.classList.remove('is-busy');
        this.form.classList.add('is-done');
        if (this.input) this.input.value = '';

        var ok     = this.run.filter(function (i) { return i.state === 'done'; }).length;
        var failed = this.run.filter(function (i) { return i.state === 'error'; }).length;
        var line   = this.outcome();
        if (this.closing) {
            this.closing.textContent = line;
            this.closing.hidden      = line === '';
        }

        if (_Z77.core && _Z77.core.flash) {
            if (failed === 0 && ok === 0) {
                // Nothing stored: the line says it for as long as the rows stand. Where nobody can
                // see it (the `cell` window was closed, a partial without the line) a flash does.
                if (!this.closing || this.closing.getClientRects().length === 0) _Z77.core.flash.show('info', line);
            } else if (failed === 0) {
                _Z77.core.flash.show('success', ok === 1 ? _tr('js.upload.flashOne', 'Datei hochgeladen') : _tr('js.upload.flashMany', '{$count} Dateien hochgeladen', { count: ok }));
            } else {
                _Z77.core.flash.show('error', failed === 1
                    ? '1 Datei nicht übernommen, der Grund steht bei der Datei'
                    : failed + ' Dateien nicht übernommen, die Gründe stehen bei den Dateien');
            }
        }

        // Now the endpoint's instructions — all of them when every file got through. On a
        // run with a refused file only those that leave the rows alone: a command may close
        // the modal, reload, or replace the pane the rows live in, and the reason a file was
        // refused stands in its row — carrying that out would hide exactly what the user has
        // to read. A `replace-html` of a region OUTSIDE the rows (a list beside the upload)
        // still runs, so the files that did get through show up (owner 2026-11-13: one ZIP
        // refused, the XML imported, and the list stayed empty until F5).
        // `always: true` on a command (opt-in, the DMS video window, 2026-12-29): it runs for the
        // files that did arrive although another one was refused; what it shows must then keep
        // the refused rows readable. A command without the mark behaves as before.
        var commands = this.commands;
        this.commands = [];
        if (failed > 0) {
            var self = this;
            commands = commands.filter(function (cmd) {
                if (cmd && cmd.always === true) return true;
                return self.leavesRows(cmd);
            });
        }
        if (commands.length && _Z77.core && _Z77.core.fetch) {
            _Z77.core.fetch.handleEnvelope({ commands: commands }, this.form.getAttribute('action'));
        }
    };

    /** A `replace-html` whose target holds neither the rows nor the form — safe after a refusal. */
    Uploader.prototype.leavesRows = function (cmd) {
        if (!cmd || cmd.action !== 'replace-html' || typeof cmd.target !== 'string') return false;
        var target;
        try { target = document.querySelector(cmd.target); } catch (e) { return false; }
        return !!target && !target.contains(this.form) && !(this.list && target.contains(this.list));
    };

    /* ── wiring ─────────────────────────────────────────────────────────── */

    /**
     * The drop target: the component itself, and for the `cell` shape the WHOLE work area
     * (the board's «die Seite ist das Ziel»). `dragenter`/`dragleave` fire per element, so
     * a depth counter decides when the drag has really left.
     */
    Uploader.prototype.bindDrop = function (target) {
        var self  = this;
        var depth = 0;

        function allowed(e) {
            var items = e.dataTransfer && e.dataTransfer.items ? e.dataTransfer.items : [];
            var files = Array.prototype.filter.call(items, function (i) { return i.kind === 'file'; });
            if (files.length === 0) return true;                       // Firefox hides the list during drag
            if (!self.multiple && files.length > 1) return false;
            return files.every(function (i) {
                return self.accept.length === 0 || self.accepts({ name: '', type: i.type || '' })
                    || self.accept.some(function (entry) { return entry.charAt(0) === '.'; });   // name unknown while dragging
            });
        }

        target.addEventListener('dragenter', function (e) {
            if (!e.dataTransfer || Array.prototype.indexOf.call(e.dataTransfer.types || [], 'Files') === -1) return;
            depth++;
            self.form.classList.add(allowed(e) ? 'is-over' : 'is-over-bad');
            if (target !== self.form) target.classList.add('is-upload-target');
        });
        target.addEventListener('dragover', function (e) { e.preventDefault(); });
        target.addEventListener('dragleave', function () {
            depth = Math.max(0, depth - 1);
            if (depth === 0) self.clearOver(target);
        });
        target.addEventListener('drop', function (e) {
            e.preventDefault();
            // A `cell` component watches the whole work area, and a `drop` zone can stand
            // INSIDE that area: without this the same files would be queued twice, once per
            // component. The innermost target wins — it is the one the user aimed at.
            e.stopPropagation();
            depth = 0;
            var bad = self.form.classList.contains('is-over-bad');
            self.clearOver(target);
            if (bad) return;
            self.add(e.dataTransfer ? e.dataTransfer.files : null);
        });
    };

    Uploader.prototype.clearOver = function (target) {
        this.form.classList.remove('is-over', 'is-over-bad');
        if (target !== this.form) target.classList.remove('is-upload-target');
    };

    function bind(scope) {
        (scope || document).querySelectorAll('form[data-upload]').forEach(function (form) {
            if (form._z77Upload) return;

            var uploader = new Uploader(form);
            if (!uploader.input || !uploader.list) return;             // not our markup — leave it alone
            form._z77Upload = uploader;
            _forms.push(uploader);

            // From here the script submits, so the fallback button goes.
            form.classList.add('is-scripted');

            uploader.input.addEventListener('change', function () {
                uploader.add(uploader.input.files);
            });

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                if (uploader.input.files && uploader.input.files.length) uploader.add(uploader.input.files);
            });

            uploader.bindDrop(form);

            // The action-cell shape has no zone of its own: the work area is the target, and
            // the QUEUE leaves the button. A row with a progress bar cannot be read in a 210px
            // cell, and the cell must not grow while files upload (owner 2026-10-10) — the
            // rows run in a window (owner 2026-11-17, UPLOAD-DIALOG-001; until then they went
            // into a `[data-upload-progress]` of the page, which twenty files filled).
            if (uploader.shape === 'cell') {
                var area = document.querySelector('[data-upload-area]')
                    || document.querySelector('.be-shell-col--2, .me-shell__work, main');
                if (area) uploader.bindDrop(area);

                uploader.toWindow();
                // While a run lasts, the button shows its window again instead of the file
                // dialog (owner 2026-11-17). The label's click reaches the input as a click,
                // and so does Space on the focused input: one listener covers both.
                uploader.input.addEventListener('click', function (e) {
                    if (!uploader.panel || !uploader.pending()) return;
                    e.preventDefault();
                    uploader.show();
                });
                // `data-upload-before` (UploadPolicy::$before): the button opens a window instead
                // of the file dialog — core's `[data-window-open]` does that. During a run the
                // button still shows the run's window: this listener runs first (capture) and
                // keeps the click from core.
                var before = form.querySelector('[data-upload-before]');
                if (before) {
                    before.addEventListener('click', function (e) {
                        if (!uploader.panel || !uploader.pending()) return;
                        e.preventDefault();
                        e.stopPropagation();
                        uploader.show();
                    }, true);
                }
            }
        });
    }

    /**
     * `[data-upload-inline]` (`partials/uploadField`, owner 2026-11-19): ONE file that travels with
     * the form it stands in — no request of its own. The script only shows what was chosen (the
     * name as TEXT, never markup) with «entfernen», and takes a file dropped onto the zone into the
     * file field (`DataTransfer`, where the browser allows it). The accept list and the size are
     * the client's courtesy gate; the server checks again.
     */
    function bindInline(scope) {
        (scope || document).querySelectorAll('[data-upload-inline]').forEach(function (box) {
            if (box._z77UploadInline) return;
            box._z77UploadInline = true;
            var input = box.querySelector('input[type=file]');
            var name  = box.querySelector('[data-upload-chosen-name]');
            var pick  = box.querySelector('[data-upload-chosen-pick]');
            var clear = box.querySelector('[data-upload-clear]');
            var zone  = box.querySelector('[data-upload-zone]');
            if (!input || !name || !zone) return;
            var empty  = name.textContent;
            var accept = (box.getAttribute('data-upload-accept') || '').split(',')
                .map(function (s) { return s.trim().toLowerCase(); }).filter(function (s) { return s !== ''; });
            var max    = parseInt(box.getAttribute('data-upload-max') || '0', 10) || 0;

            function fits(file) {
                var n = (file.name || '').toLowerCase(), t = (file.type || '').toLowerCase();
                var typeOk = accept.length === 0 || accept.some(function (a) {
                    if (a.charAt(0) === '.') return n.slice(-a.length) === a;
                    if (a.slice(-2) === '/*') return t.indexOf(a.slice(0, -1)) === 0;
                    return a === t;
                });
                if (!typeOk) return _tr('js.upload.notAllowed', 'nicht erlaubt ({$types})', { types: accept.join(', ') });
                if (max > 0 && file.size > max) return _tr('js.upload.tooLarge', 'zu gross (max. {$max})', { max: _bytes(max) });
                return null;
            }
            function show() {
                var file = input.files && input.files[0];
                var bad  = file ? fits(file) : null;
                if (bad) { input.value = ''; file = null; }
                name.textContent = file ? file.name : (bad ? bad : empty);
                if (pick) pick.hidden = !!file;
                if (clear) clear.hidden = !file;
                box.classList.toggle('is-chosen', !!file);
                box.classList.toggle('is-over-bad', !!bad);
            }
            input.addEventListener('change', show);
            if (clear) clear.addEventListener('click', function () { input.value = ''; show(); input.focus(); });
            zone.addEventListener('dragover', function (e) { e.preventDefault(); box.classList.add('is-over'); });
            zone.addEventListener('dragleave', function () { box.classList.remove('is-over'); });
            zone.addEventListener('drop', function (e) {
                e.preventDefault();
                e.stopPropagation();   // a `cell` upload watching the work area must not take it too
                box.classList.remove('is-over');
                var files = e.dataTransfer ? e.dataTransfer.files : null;
                if (!files || files.length === 0) return;
                try {
                    var one = new DataTransfer();
                    one.items.add(files[0]);
                    input.files = one.files;
                } catch (err) { return; }   // an old browser: the dialog still works
                show();
            });
        });
    }

    // The pick inside the window of `before`: `[data-upload-pick="<id of the file field>"]` opens
    // that component's file dialog and closes its own window — the run's window follows.
    document.addEventListener('click', function (e) {
        var pick = e.target.closest ? e.target.closest('[data-upload-pick]') : null;
        if (!pick) return;
        var input = document.getElementById(pick.getAttribute('data-upload-pick'));
        if (!input) return;
        e.preventDefault();
        input.click();
        var windows = _Z77.core && _Z77.core.windows;
        var win = windows && windows.of ? windows.of(pick) : null;
        if (win) windows.close(win);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { bind(document); bindInline(document); });
    } else {
        bind(document);
        bindInline(document);
    }
    // A window brings its markup later (ADR-047): an inline field inside it binds on the first touch.
    ['focusin', 'dragenter', 'pointerdown'].forEach(function (type) {
        document.addEventListener(type, function (e) {
            var box = e.target && e.target.closest ? e.target.closest('[data-upload-inline]') : null;
            if (box && !box._z77UploadInline) bindInline(box.parentNode);
        }, true);
    });

    // A window or a region brings its own markup (ADR-047): bind what arrives.
    if (_Z77.core && _Z77.core.fetch) {
        _Z77.core.fetch.registerCommand('bind-upload', function (cmd) {
            // «The popup body» is that of the dialog in front (the popup stack).
            var scope = cmd.selector ? _Z77.core.popup.find(cmd.selector) : document;
            bind(scope);
            bindInline(scope);
        });
    }

    /**
     * A module registers what only it can produce per file (`data-upload-extra="<name>"`).
     * The function gets `(file, form)` and answers an object of extra form fields — a
     * string or a Blob per entry — or a promise of one.
     */
    function provider(name, fn) { _providers[name] = fn; }

    /**
     * A module registers another wire for big files (`data-upload-transport="<name>"`):
     * `{accepts(file, config), max(config), send(file, ctx)}` — see `_transports` above.
     */
    function transport(name, impl) { _transports[name] = impl; }

    return {
        bind: bind,
        provider: provider,
        transport: transport,
        of: function (form) { return form ? form._z77Upload : null; }
    };
})();
