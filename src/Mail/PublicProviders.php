<?php
declare(strict_types=1);

namespace AnyMailMcp\Mail;

/**
 * Mail providers where anyone can get an address. Many use one domain per country (yahoo.de, hotmail.co.uk),
 * so those are listed by name and match with any ending.
 */
final class PublicProviders
{
    public const MICROSOFT = 'outlook|hotmail|live|msn|windowslive';
    public const YAHOO = 'yahoo|ymail|rocketmail|aol';
    public const GMX = 'gmx';
    /** A country ending such as .de, .com or .co.uk. */
    public const ENDING = '\.(?:com?\.[a-z]{2}|[a-z]{2,4})';

    private const FAMILIES = self::MICROSOFT . '|' . self::YAHOO . '|' . self::GMX
        . '|gmail|googlemail|icloud|yandex|protonmail|tutanota|tutamail|zoho|zohomail|fastmail|mail|email|hushmail|inbox|rediffmail';

    private const DOMAINS = [
        'me.com', 'mac.com', 'proton.me', 'pm.me', 'tuta.io', 'tuta.com', 'keemail.me', 'hey.com', 'fastmail.fm', 'myyahoo.com',
        'web.de', 't-online.de', 'magenta.de', 'freenet.de', 'arcor.de', 'posteo.de', 'posteo.net', 'mailbox.org', 'online.de', 'vodafone.de', 'kabelmail.de',
        'bluewin.ch', 'hispeed.ch', 'sunrise.ch', 'aon.at', 'chello.at', 'a1.net',
        'orange.fr', 'wanadoo.fr', 'free.fr', 'laposte.net', 'sfr.fr', 'neuf.fr', 'libero.it', 'virgilio.it', 'tiscali.it', 'alice.it', 'tin.it',
        'telefonica.net', 'ziggo.nl', 'kpnmail.nl', 'planet.nl', 'telenet.be', 'skynet.be', 'wp.pl', 'o2.pl', 'onet.pl', 'interia.pl', 'seznam.cz',
        'btinternet.com', 'sky.com', 'virginmedia.com', 'ntlworld.com', 'talktalk.net', 'comcast.net', 'verizon.net', 'att.net', 'sbcglobal.net',
        'bellsouth.net', 'cox.net', 'charter.net', 'earthlink.net', 'juno.com', 'shaw.ca', 'rogers.com', 'bigpond.com', 'optusnet.com.au',
        'uol.com.br', 'bol.com.br', 'terra.com.br', 'bk.ru', 'list.ru', 'internet.ru', 'rambler.ru', 'ukr.net',
        'qq.com', 'foxmail.com', '163.com', '126.com', 'yeah.net', 'sina.com', 'sina.cn', 'sohu.com', 'naver.com', 'daum.net', 'hanmail.net',
    ];

    /** Whether strangers can have addresses on this domain (lower case), so that sharing it means nothing. */
    public static function has(string $domain): bool
    {
        return in_array($domain, self::DOMAINS, true)
            || preg_match('/^(?:' . self::FAMILIES . ')' . self::ENDING . '$/D', $domain) === 1;
    }
}
