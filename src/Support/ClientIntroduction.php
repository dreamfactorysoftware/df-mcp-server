<?php

declare(strict_types=1);

namespace DreamFactory\Core\McpServer\Support;

use DreamFactory\Core\McpServer\Client\McpDaemonClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The name an MCP client gives itself when it connects (`clientInfo` of `initialize`), for the request log.
 *
 * A client says it once. It is kept with the id of the session, which every later request of the client carries. A
 * daemon that opens no sessions (the data daemon as it comes) has none to keep it with: its requests are logged
 * under the registered name or the name of the key, all of them alike.
 */
final class ClientIntroduction
{
    private const ATTRIBUTE = 'mcp_client_name';
    private const DAYS = 7;

    /** Notes on the request who sent it, and keeps the name of a client that has just connected. Never throws. */
    public static function note(string $service, Request $request, ?string $opened): void
    {
        try {
            $name = self::nameIn((string)$request->getContent());
            $session = $name !== null ? $opened : $request->headers->get('Mcp-Session-Id');
            if (!is_string($session) || $session === '') {
                return;
            }
            $key = 'mcp.client_name.' . hash('sha256', $service . "\n" . $session);
            if ($name !== null) {
                Cache::put($key, $name, self::DAYS * 86400);
            } else {
                $name = Cache::get($key);
            }
            if (is_string($name)) {
                $request->attributes->set(self::ATTRIBUTE, $name);
            }
        } catch (\Throwable $e) {
            // the log has the registered name then
        }
    }

    /** The name noted on the request; null when the client gave none. */
    public static function of(Request $request): ?string
    {
        $name = $request->attributes->get(self::ATTRIBUTE);

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** The title, else the name, in the body of an `initialize`; null for any other request. */
    public static function nameIn(string $body): ?string
    {
        if (!str_contains($body, 'initialize')) {
            return null;
        }
        $message = json_decode($body, true);
        if (!is_array($message) || ($message['method'] ?? null) !== 'initialize') {
            return null;
        }
        $client = $message['params']['clientInfo'] ?? null;
        foreach (['title', 'name'] as $field) {
            $given = is_array($client) ? $client[$field] ?? null : null;
            $name = is_string($given) ? McpDaemonClient::clientHeaderValue((string)preg_replace('/[^\x21-\x7E]+/', ' ', $given)) : null;
            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }
}
