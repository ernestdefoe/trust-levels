<?php

namespace ErnestDefoe\TrustLevels\Watch;

/**
 * Finding links: in a post's parsed XML (what the formatter turned into a
 * link, so Markdown, BBCode and autolinks all count) and in plain profile text
 * (no formatter there, so written-out addresses count too).
 */
class Links
{
    /** Endings that make "word.ending" an address in plain text; kept short so "Node.js" or "e.g." never count. */
    private const TLDS = 'com|net|org|info|biz|io|co|me|us|uk|de|ru|cn|in|xyz|top|site|online|shop|store|app|dev|pro|club|live|click|link|vip|win|bet|casino|loan|tk|ml|ga|cf|gq|ly|to|cc|ws';

    /**
     * Outside links in parsed post XML: absolute URLs and email addresses,
     * normalised, without the forum's own host.
     *
     * @return string[]
     */
    public static function inXml(string $xml, string $ownHost = ''): array
    {
        if ($xml === '' || $xml[0] !== '<') {
            return [];
        }

        preg_match_all('/<(?:URL|LINK)\b[^>]*?\surl="([^"]*)"/', $xml, $urls);
        preg_match_all('/<EMAIL\b[^>]*?\semail="([^"]*)"/', $xml, $emails);

        $out = [];
        foreach ($urls[1] as $url) {
            $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($host === '' || ($ownHost !== '' && ($host === $ownHost || str_ends_with($host, '.'.$ownHost)))) {
                continue;
            }

            $out[self::normalise($url, $host)] = true;
        }

        foreach ($emails[1] as $email) {
            $out['mailto:'.strtolower(trim(html_entity_decode($email, ENT_QUOTES | ENT_HTML5, 'UTF-8')))] = true;
        }

        return array_keys($out);
    }

    /** Links in $after that $before did not have. @return string[] */
    public static function added(string $before, string $after, string $ownHost = ''): array
    {
        return array_values(array_diff(self::inXml($after, $ownHost), self::inXml($before, $ownHost)));
    }

    /** Whether plain text carries a link: a URL, www., an email address or a written-out domain. */
    public static function inText(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        return (bool) preg_match(
            '~[a-z][a-z0-9+.-]*://|\bwww\.|[^\s@<>()]+@[^\s@<>()]+\.[a-z]{2,}|\b[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9-]+)*\.(?:'.self::TLDS.')\b(?!\.[a-z])~iu',
            $text
        );
    }

    private static function normalise(string $url, string $host): string
    {
        $parts = parse_url($url) ?: [];
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return preg_replace('/^www\./', '', $host).$path.$query;
    }
}
