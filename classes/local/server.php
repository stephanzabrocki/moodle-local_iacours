<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * MCP protocol.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours\local;

/**
 * MCP protocol over JSON-RPC, without a session.
 */
class server {
    /** @var string[] protocol versions, newest first */
    private const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /**
     * Prepares the server for one course.
     *
     * @param int $courseid
     * @param bool $tracking whether the tracking of students by codes is open
     */
    public function __construct(
        /** @var int course the key gives access to */
        private readonly int $courseid,
        /** @var bool whether the tracking of students by codes is open */
        private readonly bool $tracking = false
    ) {
    }

    /**
     * Answers a message, or returns null for a notification.
     *
     * @param mixed $message decoded JSON-RPC message
     * @return array|null
     */
    public function respond(mixed $message): ?array {
        if (!is_array($message) || ($message['jsonrpc'] ?? '') !== '2.0' || !is_string($message['method'] ?? null)) {
            return self::failure(null, -32600, 'Invalid Request');
        }
        if (!array_key_exists('id', $message)) {
            return null;
        }
        $id = is_string($message['id']) || is_int($message['id']) ? $message['id'] : null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        return match ($message['method']) {
            'initialize' => self::success($id, $this->initialise($params)),
            'ping' => self::success($id, new \stdClass()),
            'tools/list' => self::success($id, ['tools' => tools::definitions($this->tracking)]),
            'tools/call' => self::success($id, $this->call($params)),
            default => self::failure($id, -32601, 'Method not found'),
        };
    }

    /**
     * Presents the server.
     *
     * @param array $params parameters of the message
     * @return array
     */
    private function initialise(array $params): array {
        $wanted = $params['protocolVersion'] ?? '';
        $instructions = get_string('mcpinstructions', 'local_iacours');
        if ($this->tracking) {
            $instructions .= ' ' . get_string('mcpinstructionstracking', 'local_iacours');
        }
        return [
            'protocolVersion' => in_array($wanted, self::VERSIONS, true) ? $wanted : self::VERSIONS[0],
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => ['name' => 'moodle-iacours', 'version' => '0.4.0'],
            'instructions' => $instructions,
        ];
    }

    /**
     * Runs a tool.
     *
     * @param array $params name and arguments of the tool
     * @return array
     */
    private function call(array $params): array {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        try {
            $result = (new tools($this->courseid, $this->tracking))->execute($name, $args);
            $text = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
        } catch (tool_exception $e) {
            $text = $e->getMessage();
        } catch (\required_capability_exception) {
            $text = get_string('nocapability', 'local_iacours');
        } catch (\Throwable $e) {
            // The original message may contain a name: it stays in the server log.
            $reference = bin2hex(random_bytes(4));
            debugging("local_iacours $reference: " . $e->getMessage() . "\n" . $e->getTraceAsString(), DEBUG_NORMAL);
            // The administrator needs a trace even when debugging is off.
            // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
            error_log("local_iacours $reference: " . get_class($e) . ' ' . $e->getFile() . ':' . $e->getLine());
            $text = get_string('servererror', 'local_iacours', $reference);
        }
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }

    /**
     * Builds a successful response.
     *
     * @param string|int|null $id message identifier
     * @param mixed $result
     * @return array
     */
    private static function success(string|int|null $id, mixed $result): array {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * Builds an error response.
     *
     * @param string|int|null $id message identifier
     * @param int $code JSON-RPC error code
     * @param string $message
     * @return array
     */
    public static function failure(string|int|null $id, int $code, string $message): array {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
