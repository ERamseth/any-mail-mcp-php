<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

use AnyMailMcp\Account;
use AnyMailMcp\I18n;
use AnyMailMcp\UserError;
use DirectoryTree\ImapEngine\MessageInterface;

/** Answers calendar invitations (iMIP REPLY) found in a message. */
final class Invites
{
    public function __construct(private readonly MailService $mail, private readonly Outbox $outbox)
    {
    }

    public function respond(array $acc, string $folder, int $uid, string $response, ?string $comment, bool $send): array
    {
        $map = ['accept' => 'ACCEPTED', 'decline' => 'DECLINED', 'tentative' => 'TENTATIVE'];
        if (!isset($map[$response])) {
            throw new UserError('response must be accept, decline or tentative');
        }
        if ($send) {
            Account::requirePermission($acc, 'send');
        }
        $im = $this->mail->imap($acc);
        $m = $im->fetch($folder, $uid);
        $inv = self::find($this->mail, $acc, $folder, $m, $im->body($m));
        if ($inv === null) {
            throw new UserError('No calendar invitation found in this message');
        }
        if ($inv['method'] !== 'REQUEST') {
            throw new UserError('This message is a calendar ' . ($inv['method'] ?: 'object') . ', not an invitation (REQUEST)');
        }
        $org = $inv['organizer'];
        if (!filter_var($org, FILTER_VALIDATE_EMAIL)) {
            $org = (string) (($m->replyTo() ?? $m->from())?->email() ?? '');
        }
        $org = Mime::address($org);
        // The answer counts for the address that was invited: the instruction address, if an instructor invited that one.
        $invited = array_map('strtolower', array_column($inv['attendees'], 'email'));
        $attendee = array_values(array_intersect(Instructions::ownAddresses($acc), $invited))[0] ?? Instructions::sender($acc, [$org]);
        $verb = I18n::t($acc['language'], 'invite.' . $response);
        $c = [
            'to' => [$org], 'cc' => [], 'bcc' => [],
            'subject' => $verb . ': ' . trim((string) preg_replace('/\s+/u', ' ', $inv['summary'])), // a title may span lines
            'body' => $verb . ': ' . $inv['summary'] . ($comment ? "\n\n" . $comment : ''),
            'html' => null,
            'attachments' => [['name' => 'invite.ics', 'mime' => 'text/calendar; method=REPLY; charset=UTF-8',
                'data' => Invite::reply($inv, $attendee, $map[$response], $comment)]],
        ];
        $out = ['invite' => Invite::public($inv), 'response' => $map[$response], 'organizer' => $org];
        if ($send) {
            return $out + $this->outbox->sendMessage($acc, $c);
        }
        return $out + $this->outbox->saveDraft($acc, $c) + ['note' => 'Saved as a draft. Call again with send true (after the user approved) to send it.'];
    }

    /**
     * Parsed invitation from the message body or an .ics attachment, or null. An attached file is only read where
     * the AI may open it (see MailService::attachmentsClosed()).
     */
    public static function find(MailService $mail, array $acc, string $folder, MessageInterface $m, array $body): ?array
    {
        if ($body['calendar'] !== '' && ($i = Invite::parse($body['calendar']))) {
            return $i;
        }
        if ($body['attachments'] === [] || $mail->attachmentsClosed($acc, $folder, $m) !== null) {
            return null;
        }
        foreach ($body['attachments'] as $att) {
            if ((preg_match('/\.ics$/i', $att['name']) || str_starts_with($att['mime_type'], 'text/calendar'))
                && $att['size_bytes'] <= 2_000_000) { // a large calendar export is no invitation; reading must not fail on it
                $p = $mail->imap($acc)->partOf($folder, $m, $att['section'], 2_000_000);
                if (!$mail->passedOn($p['data']) && ($i = Invite::parse($p['data']))) {
                    return $i;
                }
            }
        }
        return null;
    }
}
