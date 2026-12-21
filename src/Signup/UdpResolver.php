<?php

namespace ErnestDefoe\TrustLevels\Signup;

/**
 * A small DNS client over UDP with its own timeout. PHP's dns_get_record()
 * and getmxrr() wait on the system resolver for as long as it likes (10 s or
 * more on a bad day), which a sign-up form must not do. Asks for MX, then, with
 * none, A and AAAA (RFC 5321's implicit MX). Anything odd is `unknown`.
 */
class UdpResolver implements Resolver
{
    private const MX = 15;
    private const A = 1;
    private const AAAA = 28;

    /** Seconds for each query, and for the whole lookup. */
    public function __construct(private float $timeout = 1.5, private float $budget = 3.0, private ?string $server = null)
    {
    }

    public function mail(string $domain): array
    {
        $started = microtime(true);
        $mx = $this->query($domain, self::MX);

        if ($mx === null) {
            return ['status' => 'unknown', 'hosts' => []];
        }

        if ($mx['rcode'] === 3) {
            return ['status' => 'none', 'hosts' => []];
        }

        $hosts = array_values(array_filter($mx['answers'], fn ($h) => $h !== ''));

        if ($mx['answers'] && ! $hosts) {
            return ['status' => 'none', 'hosts' => []]; // null MX: "this domain takes no mail" (RFC 7505)
        }

        if ($hosts) {
            return ['status' => 'ok', 'hosts' => $hosts];
        }

        foreach ([self::A, self::AAAA] as $type) {
            if (microtime(true) - $started > $this->budget) {
                return ['status' => 'unknown', 'hosts' => []];
            }

            $r = $this->query($domain, $type);

            if ($r === null) {
                return ['status' => 'unknown', 'hosts' => []];
            }

            if ($r['answers']) {
                return ['status' => 'ok', 'hosts' => [$domain]];
            }
        }

        return ['status' => 'none', 'hosts' => []];
    }

    /** @return array{rcode: int, answers: string[]}|null null when there was no usable answer */
    private function query(string $domain, int $type): ?array
    {
        $server = $this->server ?? self::nameserver();
        $id = random_int(0, 0xFFFF);
        $packet = self::packet($id, $domain, $type);

        if ($server === null || $packet === null) {
            return null;
        }

        $socket = @stream_socket_client('udp://'.$server.':53', $errno, $error, $this->timeout);

        if (! $socket) {
            return null;
        }

        stream_set_timeout($socket, (int) $this->timeout, (int) (fmod($this->timeout, 1) * 1e6));
        $reply = fwrite($socket, $packet) === strlen($packet) ? fread($socket, 4096) : false;
        fclose($socket);

        return is_string($reply) ? self::parse($reply, $id, $type) : null;
    }

    public static function packet(int $id, string $domain, int $type): ?string
    {
        $name = '';
        foreach (explode('.', rtrim($domain, '.')) as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }
            $name .= chr(strlen($label)).$label;
        }

        return pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0).$name."\0".pack('nn', $type, 1);
    }

    /**
     * Answers of the asked type: MX hosts (lower case, '' for a null MX) or
     * the count of addresses as '1' entries. Null for a wrong id, a truncated
     * or failed reply (other than NXDOMAIN), or anything unreadable.
     *
     * @return array{rcode: int, answers: string[]}|null
     */
    public static function parse(string $reply, int $id, int $type): ?array
    {
        if (strlen($reply) < 12) {
            return null;
        }

        $h = unpack('nid/nflags/nqd/nan', $reply);
        $rcode = $h['flags'] & 0xF;

        if ($h['id'] !== $id || ! ($h['flags'] & 0x8000) || ($h['flags'] & 0x0200) || ! in_array($rcode, [0, 3], true)) {
            return null;
        }

        $offset = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            if (self::name($reply, $offset) === null) {
                return null;
            }
            $offset += 4;
        }

        $answers = [];
        for ($i = 0; $i < $h['an']; $i++) {
            if (self::name($reply, $offset) === null || strlen($reply) < $offset + 10) {
                return null;
            }

            $rr = unpack('ntype/nclass/Nttl/nlength', $reply, $offset);
            $offset += 10;
            $end = $offset + $rr['length'];

            if (strlen($reply) < $end) {
                return null;
            }

            if ($rr['type'] === $type) {
                if ($type === self::MX) {
                    $at = $offset + 2;
                    $host = self::name($reply, $at);
                    if ($host === null) {
                        return null;
                    }
                    $answers[] = strtolower($host);
                } else {
                    $answers[] = '1';
                }
            }

            $offset = $end;
        }

        return ['rcode' => $rcode, 'answers' => $answers];
    }

    /** A (possibly compressed) name at $offset, which moves past it. '' is the root. */
    private static function name(string $msg, int &$offset): ?string
    {
        $labels = [];
        $at = $offset;
        $jumped = false;

        for ($hops = 0; $hops < 64; $hops++) {
            if ($at >= strlen($msg)) {
                return null;
            }

            $len = ord($msg[$at]);

            if ($len === 0) {
                if (! $jumped) {
                    $offset = $at + 1;
                }

                return implode('.', $labels);
            }

            if (($len & 0xC0) === 0xC0) {
                if ($at + 1 >= strlen($msg)) {
                    return null;
                }
                if (! $jumped) {
                    $offset = $at + 2;
                }
                $at = (($len & 0x3F) << 8) | ord($msg[$at + 1]);
                $jumped = true;
                continue;
            }

            if ($len > 63 || $at + 1 + $len > strlen($msg)) {
                return null;
            }

            $labels[] = substr($msg, $at + 1, $len);
            $at += 1 + $len;
        }

        return null;
    }

    private static function nameserver(): ?string
    {
        $conf = @file_get_contents('/etc/resolv.conf');

        if (is_string($conf) && preg_match('/^\s*nameserver\s+([0-9.]+)\s*$/m', $conf, $m)) {
            return $m[1];
        }

        return null;
    }
}
