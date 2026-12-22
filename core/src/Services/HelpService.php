<?php

namespace Z77\Core\Services;

use Z77\Core\DI,
    Z77\Shared\Libraries\Convention\Naming;

/**
 * Help as a framework service (ADR-048): a controller attaches the help that belongs to the
 * answer it is building — any module, backend, member or frontend alike.
 *
 *   $this->help->attach('Backend/JournalController/oneLine.help', self::NS, ['form' => $form], 'Einzelbuchung');
 *
 * The text is a template (`*.help.tpl.php`) in the normal template tree — a project overrides
 * or adds it under `override/`. It is rendered with the controller's variables (live values
 * allowed) and travels INSIDE the answer as `<template data-help>` at the end of `main` (the
 * base controller hands it to the view as `helpBlock`, HtmlView appends it), page and fetch
 * mode alike: no help route, no second request. Where help is attached a «Hilfe» trigger
 * appears (the window's title bar via core.js; on a page «? Hilfe» in the shell's top bar,
 * `partials/helpTrigger`, HELP-002); a click opens the help window (core.js
 * `_Z77.core.help`). Nothing attached → nothing rendered.
 *
 * A LIST screen attaches with `toolbar: true` (owner 2026-10-20, HELP-003): the trigger then
 * stands at the right end of the list's toolbar (backend shell, slot hc2) instead of the top
 * bar — one help button per page, beside the tabs and tools it explains. The base controller
 * hands the choice to the view as `helpInToolbar`.
 *
 * One help per answer: a second attach replaces the first — the controller decides.
 *
 * A CONFIRM page or window without a help of its own shows the help of the screen it comes from
 * (owner 2026-12-22, HELP-INHERIT-001): its action calls {@see inherit()} with that screen's help —
 * the same template, context and title, no second text to maintain. Opt-in, per confirm:
 *
 *   $this->help->inherit('Backend/DunningController/list.help', self::NS, [], 'Hilfe: Mahnungen');
 *
 * The confirm's WARNING stays on the page (backend-screen.md §5); only explanations are inherited.
 *
 * Every help template is also a topic of the backend KI-Assistent (ADR-055): the knowledge
 * index ({@see \Z77\Core\Kibot\HelpKnowledge}) names each template by {@see topicIdFor()},
 * and the transport block carries the same id as `data-help-topic`, so the assistant knows
 * which help belongs to the screen it is asked from.
 *
 * «Hilfe ergänzen» (owner 2026-11-15, ADR-048 addendum): the installation's own text to a help
 * ({@see HelpAddition}, plain text under `data/help/`) is appended to the help as its last
 * section (`partials/helpAddition`, `[data-help-addition]`). Where the shell grants editing
 * ({@see editAt()} — the backend for an admin), the block carries `data-help-edit` = the edit
 * window's URL; core.js then shows the pencil in the help window's head. The URL is a UI hint
 * only: the edit action checks the rights again.
 */
class HelpService
{
    private ?array $attached = null;
    private string $editUrl  = '';
    private ?HelpAddition $additions;

    public function __construct(?HelpAddition $additions = null)
    {
        $this->additions = $additions;
    }

    public function attach(string $path, string $nameSpace, array $context = [], string $title = '', bool $toolbar = false): void
    {
        $this->attached = ['path' => $path, 'nameSpace' => $nameSpace, 'context' => $context, 'title' => $title, 'toolbar' => $toolbar, 'inherited' => false];
    }

    /**
     * HELP-INHERIT-001: the help of the screen the confirm comes from, given as that screen attaches
     * it. Unlike {@see attach()}: a help the answer attached itself is kept (the confirm's own help
     * wins, in either order — a later attach() replaces this one); the trigger never stands in a list
     * toolbar (a confirm has none — the window's title bar or the top bar); the transport block says
     * `data-help-inherited`. The topic id stays the origin's, so the KI-Assistent answers from it.
     */
    public function inherit(string $path, string $nameSpace, array $context = [], string $title = ''): void
    {
        if ($this->attached !== null && !$this->attached['inherited']) {
            return;
        }
        $this->attached = ['path' => $path, 'nameSpace' => $nameSpace, 'context' => $context, 'title' => $title, 'toolbar' => false, 'inherited' => true];
    }

    /** Whether the attached help is the one of the screen the confirm comes from (HELP-INHERIT-001). */
    public function isInherited(): bool
    {
        return $this->attached['inherited'] ?? false;
    }

    public function has(): bool
    {
        return $this->attached !== null;
    }

    /** Whether the trigger stands in the list's toolbar instead of the top bar (HELP-003). */
    public function inToolbar(): bool
    {
        return $this->attached['toolbar'] ?? false;
    }

    public function title(): string
    {
        return $this->attached['title'] ?? '';
    }

    /** The assistant topic id of the attached help (ADR-055); '' without help. */
    public function topicId(): string
    {
        return $this->attached === null ? '' : self::topicIdFor($this->attached['path'], $this->attached['nameSpace']);
    }

    /**
     * The stable topic id of a help template: namespace without the vendor prefix plus the
     * template path without `.help`, as a slug — `Z77\Module\Order` +
     * `Backend/OrderController/edit.help` → `module-order-backend-order-controller-edit`.
     * KiBot allows 64 characters; a longer id keeps its start and ends in a short hash.
     */
    public static function topicIdFor(string $path, string $nameSpace): string
    {
        $ns   = preg_replace('/^Z77\\\\/', '', trim($nameSpace, '\\')) ?? $nameSpace;
        $path = preg_replace('/\.help(\.tpl\.php)?$/', '', $path) ?? $path;
        $id   = Naming::toSlug(str_replace(['\\', '/'], ' ', $ns . ' ' . $path));
        $id   = preg_replace('/-+/', '-', $id) ?? $id;
        return strlen($id) <= 64 ? $id : substr($id, 0, 55) . '-' . substr(md5($id), 0, 8);
    }

    /**
     * The shell grants editing the help's addition: `$url` is the edit window's address, the
     * topic id is appended as `?topic=`. '' = no editing (the default — member, frontend, a
     * backend user below admin). A UI hint only; the edit action checks the rights itself.
     */
    public function editAt(string $url): void
    {
        $this->editUrl = $url;
    }

    /** The installation's additions ({@see HelpAddition::forInstallation()} unless one was injected). */
    public function additions(): HelpAddition
    {
        return $this->additions ??= HelpAddition::forInstallation();
    }

    /**
     * The addition of a help as its section (`partials/helpAddition`); '' when it has none.
     */
    public function additionHtml(string $topicId): string
    {
        $paragraphs = HelpAddition::paragraphs($this->additions()->load($topicId));
        return $paragraphs === []
            ? ''
            : (new TemplateRenderer('Z77\\Shared'))->partial('partials/helpAddition', ['paragraphs' => $paragraphs], 'Z77\\Shared');
    }

    /** The attached help as its transport block; '' without help. A missing template is the developer's error and throws. */
    public function render(): string
    {
        if ($this->attached === null) {
            return '';
        }
        $file  = DI::getFileFinder()->getFirstTplMatch($this->attached['path'] . '.tpl.php', $this->attached['nameSpace']);
        $html  = (new TemplateRenderer($this->attached['nameSpace']))->render($file, $this->attached['context']);
        $topic = $this->topicId();
        $edit  = $this->editUrl === ''
            ? ''
            : ' data-help-edit="' . htmlspecialchars($this->editUrl . '?topic=' . rawurlencode($topic), ENT_QUOTES) . '"';

        return '<template data-help data-help-title="' . htmlspecialchars($this->attached['title'], ENT_QUOTES)
            . '" data-help-topic="' . htmlspecialchars($topic, ENT_QUOTES) . '"' . ($this->attached['inherited'] ? ' data-help-inherited' : '') . $edit . '>'
            . $html . $this->additionHtml($topic) . '</template>';
    }
}
