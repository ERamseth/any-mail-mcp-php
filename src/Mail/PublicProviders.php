<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

/**
 * Names of mail providers that use one domain per country (yahoo.de, hotmail.co.uk): they match with any ending.
 */
final class PublicProviders
{
    public const MICROSOFT = 'outlook|hotmail|live|msn|windowslive';
    public const YAHOO = 'yahoo|ymail|rocketmail|aol';
    public const GMX = 'gmx';
    /** A country ending such as .de, .com or .co.uk. */
    public const ENDING = '\.(?:com?\.[a-z]{2}|[a-z]{2,4})';
}
