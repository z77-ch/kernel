<?php

namespace Z77\Shared\Seo;

use Z77\Core\DI;
use Z77\Shared\Mail\EmailService;

/**
 * Tells the administrator about addresses that need a decision (SEO-AREA-001 §6.3). Called by the daily
 * job alone, never by a button, so never from a staging door. An address is named once: the stock keeps
 * the mark until the address needs no decision any more.
 *
 * Recipients: the form key {@see FORM_KEY} (Service › E-Mail). Without one nothing is sent and nothing
 * is marked, so the first mail after a recipient is set names everything that is open.
 */
final class SeoCheckMailer
{
    public const FORM_KEY = 'seoCheck';

    /** The screen the mail leads to. */
    private const SCREEN = '/backend/seo/address-check/list';

    /** How many addresses of each kind the mail names; the screen shows all. */
    private const NAMED = 50;

    /**
     * @return string one line for the job's log
     * @throws \RuntimeException when the mail was refused; nothing is marked, the next run tries again
     */
    public function send(CheckResult $result, AddressDecisions $decisions): string
    {
        $open   = $result->toDecide($decisions);
        $stock  = new AddressStock();
        $mailed = array_flip(array_column(array_filter($stock->all(), static fn(KnownAddress $row): bool => $row->isMailed), 'address'));
        $new    = array_values(array_filter($open, static fn(string $address): bool => !isset($mailed[$address])));
        $still  = array_values(array_diff($open, $new));
        $mail   = DI::getEmailService();
        if ($new === [] || !$this->hasRecipient($mail)) {
            $stock->mailed($still, $result->checkedAt);

            return $new === [] ? 'nothing new to mail' : count($new) . ' new, no recipient for ' . self::FORM_KEY;
        }

        $named = ['missing' => [], 'target' => []];
        foreach ($new as $address) {
            $named[$result->stateOf($address, $decisions) === AddressState::TargetMissing ? 'target' : 'missing'][] = AddressPath::display($address);
        }
        $sent = $mail->sendForm(self::FORM_KEY, [
            'siteName' => (string) parse_url(CANONICAL_BASE_URL, PHP_URL_HOST),
            'missing'  => $named['missing'],
            'target'   => $named['target'],
            'limit'    => self::NAMED,
            'url'      => CANONICAL_BASE_URL . self::SCREEN,
        ]);
        if (!$sent) {
            throw new \RuntimeException('The mail ' . self::FORM_KEY . ' was not sent: ' . implode('; ', $mail->getLastErrors()));
        }
        $stock->mailed($open, $result->checkedAt);

        return count($new) . ' new address(es) mailed';
    }

    /** A project with its own emailConfig may not have the entry yet; the daily job must not fail for that. */
    private function hasRecipient(EmailService $mail): bool
    {
        return DI::getConfigManager()->getArrayConfig('Config/emailConfig', 'Z77\\Shared')->get(['forms', self::FORM_KEY], null) !== null
            && $mail->formRecipients(self::FORM_KEY)['to'] !== [];
    }
}
