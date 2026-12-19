<?php
declare(strict_types=1);

namespace AnyMailMcp;

/** Texts the server itself writes into e-mails. Tool descriptions stay English (model-facing). */
final class I18n
{
    /** code => name */
    public const LANGUAGES = ['en' => 'English', 'de' => 'Deutsch'];

    private const TEXT = [
        'en' => [
            'invite.accept' => 'Accepted',
            'invite.decline' => 'Declined',
            'invite.tentative' => 'Tentative',
            'quote.header' => '--- Original message ---',
            'quote.from' => 'From',
            'quote.date' => 'Date',
            'quote.subject' => 'Subject',
            'reply.prefix' => 'Re: ',
            'forward.prefix' => 'Fwd: ',
            'copy.prefix' => 'Copy: ',
            'copy.body' => "Copy of an e-mail that %s sent to %s (%s).\nThe e-mail is attached as it went out.",
            'copy.too_large' => 'The e-mail is too large to attach; it is in the Sent folder of the mailbox.',
        ],
        'de' => [
            'invite.accept' => 'Zugesagt',
            'invite.decline' => 'Abgesagt',
            'invite.tentative' => 'Mit Vorbehalt',
            'quote.header' => '--- Ursprüngliche Nachricht ---',
            'quote.from' => 'Von',
            'quote.date' => 'Datum',
            'quote.subject' => 'Betreff',
            'reply.prefix' => 'Re: ',
            'forward.prefix' => 'WG: ',
            'copy.prefix' => 'Kopie: ',
            'copy.body' => "Kopie einer E-Mail, die %s an %s gesendet hat (%s).\nDie E-Mail ist angehängt, wie sie verschickt wurde.",
            'copy.too_large' => 'Die E-Mail ist zu groß zum Anhängen; sie liegt im Ordner „Gesendet“ des Postfachs.',
        ],
    ];

    public static function t(string $lang, string $key): string
    {
        return self::TEXT[$lang][$key] ?? self::TEXT['en'][$key] ?? $key;
    }
}
