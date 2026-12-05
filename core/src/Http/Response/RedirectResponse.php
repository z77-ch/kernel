<?php

namespace Z77\Core\Http\Response;

/**
 * RedirectResponse
 *
 * Sends an HTTP redirect header. No output, no LayoutManager.
 * preRender() is never called for this response type.
 *
 * Usage in action:
 *   return $this->redirect('/login');
 *   return $this->redirect('/dashboard', 301);
 *
 * To carry a flash or message across the redirect, push it via MessageService
 * (e.g. $this->messageService->pushFlashAfterRedirect(...)) before returning.
 */
class RedirectResponse implements ResponseInterface
{
    private bool $noStore = false;

    public function __construct(
        private string $url,
        private int $status = 302
    ) {}

    /**
     * `Cache-Control: no-store` on the redirect — set by the kernel on a session-free branch whose
     * URL carries a token (CapabilityPostGuard::finish()): neither a browser nor a proxy keeps it.
     */
    public function noStore(): self
    {
        $this->noStore = true;
        return $this;
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Location: ' . $this->url);
        if ($this->noStore) {
            header('Cache-Control: no-store');
        }
    }
}
