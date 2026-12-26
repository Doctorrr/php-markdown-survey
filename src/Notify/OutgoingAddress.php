<?php

declare(strict_types=1);

namespace MarkSurvey\Notify;

/**
 * Local IP address for connections to SMTP and Telegram ("outgoing_ip" in config.php).
 *
 * PHP only raises a warning when it cannot use the "bindto" address and then connects from the default one.
 * Here the address is checked first, and the server is resolved to the same IP version, so that cannot happen.
 */
final class OutgoingAddress
{
    private readonly bool $v6;

    public function __construct(private readonly string $ip = '')
    {
        $this->v6 = str_contains($ip, ':');
    }

    /**
     * Address to connect to. Without an outgoing IP the host name is returned unchanged.
     *
     * @throws \RuntimeException when the outgoing IP cannot be used for this host
     */
    public function target(string $host): string
    {
        if ($this->ip === '') {
            return $host;
        }
        if (filter_var($this->ip, FILTER_VALIDATE_IP) === false) {
            throw new \RuntimeException("config: outgoing_ip \"{$this->ip}\" is not an IP address");
        }
        $probe = @stream_socket_server('tcp://' . $this->bind());
        if ($probe === false) {
            throw new \RuntimeException("config: outgoing_ip {$this->ip} is not available on this server");
        }
        fclose($probe);

        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $address = str_contains($literal, ':') === $this->v6 ? $literal : null;
        } elseif ($this->v6) {
            $address = (@dns_get_record($host, DNS_AAAA) ?: [])[0]['ipv6'] ?? null;
        } else {
            $address = (gethostbynamel($host) ?: [])[0] ?? null;
        }
        if ($address === null) {
            throw new \RuntimeException("{$host} has no " . ($this->v6 ? 'IPv6' : 'IPv4') . ' address to reach from outgoing_ip');
        }
        return $this->v6 ? "[{$address}]" : $address;
    }

    /** @return array<string,array<string,string>> stream context options */
    public function context(): array
    {
        return $this->ip === '' ? [] : ['socket' => ['bindto' => $this->bind()]];
    }

    /** @return array<int,mixed> the same for curl */
    public function curlOptions(): array
    {
        return $this->ip === '' ? [] : [
            CURLOPT_INTERFACE => 'host!' . $this->ip,
            CURLOPT_IPRESOLVE => $this->v6 ? CURL_IPRESOLVE_V6 : CURL_IPRESOLVE_V4,
        ];
    }

    private function bind(): string
    {
        return ($this->v6 ? "[{$this->ip}]" : $this->ip) . ':0';
    }
}
