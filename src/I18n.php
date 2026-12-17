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
        ],
    ];

    public static function t(string $lang, string $key): string
    {
        return self::TEXT[$lang][$key] ?? self::TEXT['en'][$key] ?? $key;
    }
}
