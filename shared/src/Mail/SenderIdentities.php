<?php

namespace Z77\Shared\Mail;

use Z77\Core\DI;
use Z77\Shared\Entities\BackendUser;

/**
 * Whose name a mail goes out in (owner decision 2026-10-23) — the ONE place a send action asks.
 * A mail a staff member triggers (an invoice's «Per E-Mail …», «Alle per E-Mail senden …» of
 * the booking print, a dunning, an order's «Senden ▾» — offer, order confirmation, delivery
 * note; later the newsletter) is signed with one of HIS sender identities: the identities of
 * the logged-in backend user, the first his default.
 *
 * The send page offers {@see all()} (preselecting {@see DEFAULT_INDEX}; a page drawn again by the
 * POST itself keeps the posted choice), the POST carries the chosen INDEX, and the server asks {@see choose()} again — an index that is not one of THIS
 * user's identities, or a user without any, is refused (Rule 7: the client only points, the
 * server decides). Without an identity there is no sending: the page shows the hint and no
 * button, the POST refuses.
 *
 * The shared partial `partials/senderIdentityField` (namespace `Z77\Shared`) renders the choice
 * from {@see viewModel()}; the outbox stores the chosen identity on the row (module-mailing,
 * `OutboxDraft::withSender()`).
 */
final class SenderIdentities
{
    /** The first identity is the user's default. */
    public const DEFAULT_INDEX = 0;

    /** The form field a send page posts the chosen index in. */
    public const FIELD = 'sender';

    /** The hint for a user without an identity — the page and the refused POST say the same. */
    public const MISSING = 'Erfasse zuerst eine E-Mail an deinem User.';

    /**
     * Where a user maintains his identities: the user administration of module-backend
     * (System › Benutzer, the row's «Bearbeiten»). Offered as a link only when the user can
     * reach it ({@see editUrl()}).
     */
    public const USER_ADMIN_URL = '/backend/system/backend-user/list';

    /** What the page preselects: the index {@see choose()} was last asked for or {@see preselect()} found, when it is one of this user's. */
    private int $chosen = self::DEFAULT_INDEX;

    public function __construct(private ?BackendUser $user)
    {
    }

    /** The identities of the logged-in backend user (none in the CLI or for a member). */
    public static function ofCurrentUser(): self
    {
        return new self(DI::getCurrentUserService()->getBackendUser());
    }

    public function user(): ?BackendUser
    {
        return $this->user;
    }

    /** The user id stored on what was sent («Ausgelöst von»); null without a backend user. */
    public function userId(): ?int
    {
        return $this->user?->getId();
    }

    /** @return list<SenderIdentity> in the user's order, the default first */
    public function all(): array
    {
        return $this->user?->getSenderIdentities() ?? [];
    }

    public function isEmpty(): bool
    {
        return $this->all() === [];
    }

    public function default(): ?SenderIdentity
    {
        return $this->all()[self::DEFAULT_INDEX] ?? null;
    }

    /**
     * The identity the POST names — re-checked here: an index of THIS user's list only, and only
     * an identity that is valid now (a stored row edited by hand is not trusted). An absent
     * index means the default (a page that showed the one identity read-only). Null = refuse.
     *
     * The choice is remembered: {@see viewModel()} of the same object preselects it, so a page the
     * POST draws again (the newsletter's test mail, a refused send) does not jump back to the first
     * identity. An index that is not one of this user's leaves the default.
     */
    public function choose(mixed $index): ?SenderIdentity
    {
        if ($index === null || $index === '') {
            $index = self::DEFAULT_INDEX;
        } elseif (is_string($index) && ctype_digit($index)) {
            $index = (int) $index;
        }
        $identity     = is_int($index) ? ($this->all()[$index] ?? null) : null;
        $this->chosen = $identity !== null ? $index : self::DEFAULT_INDEX;

        return $identity !== null && $identity->problems() === [] ? $identity : null;
    }

    /**
     * Preselects the identity a record remembers from an earlier step (a newsletter's test mail):
     * found by name and address, so an order changed meanwhile does not matter. One this user does
     * not have (any more) leaves the default. A suggestion only — the POST is judged by {@see choose()}.
     */
    public function preselect(string $name, string $email): void
    {
        foreach ($this->all() as $i => $identity) {
            if ($email !== '' && $identity->name === $name && strcasecmp($identity->email, $email) === 0) {
                $this->chosen = $i;

                return;
            }
        }
    }

    /** The user administration URL when this user may open it, '' otherwise. */
    public function editUrl(): string
    {
        if ($this->user === null) {
            return '';
        }
        try {
            $auth = DI::getAuthService();

            return $auth->canReach($auth->getCurrentUser(), 'backend', 'system', 'backend-user', 'list') ? self::USER_ADMIN_URL : '';
        } catch (\Throwable) {
            return '';   // no auth wiring (CLI, a harness) — no link rather than a broken one
        }
    }

    /**
     * What `partials/senderIdentityField` renders: the labels by index, the preselected index
     * (the one {@see choose()} was asked for in this request or {@see preselect()} found, else the default), the missing hint
     * and the edit link.
     *
     * @return array{identities: array<int, string>, selected: int, missing: string, editUrl: string, field: string}
     */
    public function viewModel(): array
    {
        $labels = [];
        foreach ($this->all() as $i => $identity) {
            $labels[$i] = $identity->label();
        }

        return [
            'identities' => $labels,
            'selected'   => $this->chosen,
            'missing'    => $labels === [] ? self::MISSING : '',
            'editUrl'    => $labels === [] ? $this->editUrl() : '',
            'field'      => self::FIELD,
        ];
    }
}
