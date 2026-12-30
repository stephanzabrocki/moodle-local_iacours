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
 * Tests of the OAuth connections.
 *
 * @package   local_iacours
 * @copyright 2026 Stephan Zabrocki
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_iacours;

use local_iacours\local\oauth;
use local_iacours\local\oauth_client;
use local_iacours\local\oauth_grant;
use local_iacours\local\token;

/**
 * Checks that only the right AI service gets in, in the right course, and that a stolen code or token is useless.
 *
 * @covers \local_iacours\local\oauth
 * @covers \local_iacours\local\oauth_client
 * @covers \local_iacours\local\oauth_grant
 */
final class oauth_test extends \advanced_testcase {
    /** @var string address of the description of the client */
    private const CLIENT = 'https://ai.example.com/oauth/client.json';
    /** @var string return address of the client */
    private const RETURN = 'https://ai.example.com/callback';
    /** @var string PKCE verifier */
    private const VERIFIER = 'abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHI';
    /** @var \stdClass course record */
    private \stdClass $course;
    /** @var \stdClass teacher */
    private \stdClass $teacher;

    /**
     * Opens OAuth and creates a course with its teacher.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/filelib.php');
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_iacours');
        set_config('oauth', 1, 'local_iacours');
        set_config('oauthclients', "https://other.example.com/x.json\n" . self::CLIENT, 'local_iacours');
        set_config('oauthredirects', self::CLIENT . '|' . self::RETURN . "\n"
            . self::CLIENT . "|http://localhost/callback\n"
            . self::CLIENT . "|http://127.0.0.1/callback", 'local_iacours');
        $this->course = $this->getDataGenerator()->create_course();
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    /**
     * Loads a client whose document has these fields.
     *
     * @param array $fields
     * @return oauth_client|null
     */
    private function client(array $fields = []): ?oauth_client {
        \curl::mock_response(json_encode($fields + [
            'client_id' => self::CLIENT, 'client_name' => 'Test AI', 'redirect_uris' => [self::RETURN],
            'token_endpoint_auth_method' => 'none',
        ]));
        return oauth_client::load(self::CLIENT);
    }

    /**
     * Creates a connection and returns its code.
     *
     * @param int $days
     * @return string
     */
    private function code(int $days = 30): string {
        $challenge = rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '=');
        return oauth_grant::create($this->teacher->id, $this->course->id, $this->client(), self::RETURN, $challenge, $days);
    }

    /**
     * Exchanges a code.
     *
     * @param string $code
     * @param array $changes changed parameters
     * @return array
     */
    private function exchange(string $code, array $changes = []): array {
        return oauth_grant::answer($changes + [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLIENT, 'redirect_uri' => self::RETURN,
            'code_verifier' => self::VERIFIER, 'resource' => oauth::resource($this->course->id),
        ]);
    }

    /**
     * Renews the tokens.
     *
     * @param string $refresh
     * @param array $changes changed parameters
     * @return array
     */
    private function refresh(string $refresh, array $changes = []): array {
        return oauth_grant::answer($changes + [
            'grant_type' => 'refresh_token', 'refresh_token' => $refresh, 'client_id' => self::CLIENT,
        ]);
    }

    /**
     * Code, tokens, renewal: the normal path.
     */
    public function test_normal_path(): void {
        global $DB;
        $first = $this->exchange($this->code());
        $this->assertSame('Bearer', $first['token_type']);
        $this->assertSame(HOURSECS, $first['expires_in']);
        $grant = oauth_grant::verify($first['access_token'], $this->course->id);
        $this->assertEquals($this->teacher->id, $grant->userid);

        $second = $this->refresh($first['refresh_token']);
        $this->assertNotNull(oauth_grant::verify($second['access_token'], $this->course->id));
        $this->assertNull(oauth_grant::verify($first['access_token'], $this->course->id));

        // Neither the codes nor the tokens are stored.
        $stored = json_encode($DB->get_records('local_iacours_oauth'));
        foreach ([$second['access_token'], $second['refresh_token']] as $secret) {
            $this->assertStringNotContainsString(substr($secret, -64), $stored);
        }
    }

    /**
     * A token opens one course only, is not a key, and a key is not a token.
     */
    public function test_one_course_only(): void {
        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($this->teacher->id, $other->id, 'editingteacher');
        $tokens = $this->exchange($this->code());
        $this->assertNull(oauth_grant::verify($tokens['access_token'], $other->id));
        $this->assertNull(token::verify($tokens['access_token']));
        $this->assertNull(oauth_grant::verify($tokens['refresh_token'], $this->course->id));
        $key = token::create($this->teacher->id, $this->course->id, 'Key', 5);
        $this->assertNull(oauth_grant::verify($key, $this->course->id));
        $this->assertNotNull(token::verify($key));
    }

    /**
     * Changes that must make a code useless.
     *
     * @return array
     */
    public static function bad_exchange_provider(): array {
        return [
            'other client' => [['client_id' => 'https://other.example.com/x.json']],
            'no client' => [['client_id' => '']],
            'wrong verifier' => [['code_verifier' => str_repeat('a', 45)]],
            'no verifier' => [['code_verifier' => '']],
            'other return address' => [['redirect_uri' => 'https://evil.example.com/']],
        ];
    }

    /**
     * An invalid attempt does not revoke a code before its legitimate exchange.
     *
     * @dataProvider bad_exchange_provider
     * @param array $changes
     */
    public function test_invalid_exchange_preserves_code(array $changes): void {
        $code = $this->code();
        $this->assertSame(['error' => 'invalid_grant'], $this->exchange($code, $changes));
        $tokens = $this->exchange($code);
        $this->assertArrayHasKey('access_token', $tokens);
        $this->assertNotNull(oauth_grant::verify($tokens['access_token'], $this->course->id));
    }

    /**
     * A code or a refresh token used twice closes the connection.
     */
    public function test_replay_closes_connection(): void {
        global $DB;
        $code = $this->code();
        $tokens = $this->exchange($code);
        $this->assertSame(['error' => 'invalid_grant'], $this->exchange($code));
        $this->assertNull(oauth_grant::verify($tokens['access_token'], $this->course->id));

        $first = $this->exchange($this->code());
        $second = $this->refresh($first['refresh_token']);
        $this->assertSame(['error' => 'invalid_grant'], $this->refresh($first['refresh_token']));
        $this->assertNull(oauth_grant::verify($second['access_token'], $this->course->id));
        $this->assertSame(0, $DB->count_records('local_iacours_oauth'));
    }

    /**
     * The token address refuses anything else than the two expected requests.
     */
    public function test_bad_requests(): void {
        $this->assertSame(['error' => 'unsupported_grant_type'], oauth_grant::answer([]));
        $this->assertSame(['error' => 'unsupported_grant_type'], oauth_grant::answer(['grant_type' => 'client_credentials']));
        $this->assertSame(['error' => 'invalid_request'], oauth_grant::answer(['grant_type' => 'authorization_code']));
        $this->assertSame(['error' => 'invalid_grant'], $this->exchange('iao_x'));
        $target = ['resource' => oauth::resource($this->course->id + 1)];
        $this->assertSame(['error' => 'invalid_target'], $this->exchange($this->code(), $target));
        $tokens = $this->exchange($this->code());
        $this->assertSame(['error' => 'invalid_grant'], $this->refresh($tokens['refresh_token'], ['client_id' => 'x']));
    }

    /**
     * Codes, tokens and connections expire.
     */
    public function test_expiry(): void {
        global $DB;
        $code = $this->code();
        $DB->set_field('local_iacours_oauth', 'codeexpires', time() - 1);
        $this->assertSame(['error' => 'invalid_grant'], $this->exchange($code));

        $tokens = $this->exchange($this->code());
        $DB->set_field('local_iacours_oauth', 'accessexpires', time() - 1);
        $this->assertNull(oauth_grant::verify($tokens['access_token'], $this->course->id));
        $tokens = $this->refresh($tokens['refresh_token']);
        $this->assertNotNull(oauth_grant::verify($tokens['access_token'], $this->course->id));
        $DB->set_field('local_iacours_oauth', 'timeexpires', time() - 1);
        $this->assertNull(oauth_grant::verify($tokens['access_token'], $this->course->id));
        $this->assertSame(['error' => 'invalid_grant'], $this->refresh($tokens['refresh_token']));

        set_config('maxdays', 7, 'local_iacours');
        $this->code(500);
        $this->assertLessThanOrEqual(time() + 7 * DAYSECS, $DB->get_field('local_iacours_oauth', 'timeexpires', []));
    }

    /**
     * The access stops with the capabilities of the teacher, the account, the connector or the course.
     */
    public function test_access_stops(): void {
        global $DB;
        $tokens = $this->exchange($this->code());
        $works = fn() => oauth_grant::verify($tokens['access_token'], $this->course->id) !== null;
        $this->assertTrue($works());

        $DB->set_field('user', 'suspended', 1, ['id' => $this->teacher->id]);
        $this->assertFalse($works());
        $DB->set_field('user', 'suspended', 0, ['id' => $this->teacher->id]);
        $this->assertTrue($works());

        $context = \context_course::instance($this->course->id);
        $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        role_unassign($role, $this->teacher->id, $context->id);
        $this->assertFalse($works());
        role_assign($role, $this->teacher->id, $context->id);
        $this->assertTrue($works());

        $clients = get_config('local_iacours', 'oauthclients');
        set_config('oauthclients', '', 'local_iacours');
        $this->assertFalse($works());
        set_config('oauthclients', $clients, 'local_iacours');
        $this->assertTrue($works());

        delete_course($this->course, false);
        $this->assertSame(0, $DB->count_records('local_iacours_oauth'));
    }

    /**
     * OAuth is closed by default, and without HTTPS.
     */
    public function test_closed(): void {
        global $CFG;
        $this->assertTrue(oauth::is_open());
        $CFG->wwwroot = 'http://moodle.example.com';
        $this->assertFalse(oauth::is_open());
        $CFG->wwwroot = 'http://localhost:8080';
        $this->assertTrue(oauth::is_open());
        set_config('oauth', 0, 'local_iacours');
        $this->assertFalse(oauth::is_open());
        set_config('oauth', 1, 'local_iacours');
        set_config('enabled', 0, 'local_iacours');
        $this->assertFalse(oauth::is_open());
    }

    /**
     * A client outside the list, or with a wrong document, is refused.
     */
    public function test_clients(): void {
        $this->assertSame('Test AI', $this->client()->name);
        $this->assertNull($this->client(['client_id' => 'https://other.example.com/x.json']));
        $this->assertNull($this->client(['client_name' => '']));
        $this->assertNull($this->client(['redirect_uris' => ['http://ai.example.com/', 'javascript:alert(1)', 'https://a@b.c/']]));
        $this->assertNull($this->client(['token_endpoint_auth_method' => 'client_secret_basic']));
        $this->assertNull($this->client(['logo_uri' => str_repeat('x', 30000)]));
        // Outside the list, the address is not even opened: the prepared answer stays unused.
        \curl::mock_response('unused');
        $this->assertNull(oauth_client::load('https://evil.example.com/client.json'));
        $this->assertSame('unused', (new \curl())->get('https://ai.example.com/'));
    }

    /**
     * Return addresses, and whether they are accepted.
     *
     * @return array
     */
    public static function return_provider(): array {
        return [
            [self::RETURN, true],
            [self::RETURN . '/', false],
            [self::RETURN . '?a=1', false],
            ['https://ai.example.com:444/callback', false],
            ['http://localhost/callback', true],
            ['http://localhost:51234/callback', true],
            ['http://127.0.0.1:51234/callback', true],
            ['http://[::1]:51234/callback', false],
            ['http://localhost:51234/other', false],
            ['http://localhost:1@evil.example.com/callback', false],
            ['http://localhost.evil.example.com/callback', false],
            ['https://localhost:51234/callback', false],
            ["http://localhost:51234/callback\n", false],
            ['', false],
        ];
    }

    /**
     * Only the declared return addresses are accepted, except for the port on the teacher's computer.
     *
     * @dataProvider return_provider
     * @param string $uri
     * @param bool $accepted
     */
    public function test_return_address(string $uri, bool $accepted): void {
        $uris = [self::RETURN, 'http://localhost/callback', 'http://127.0.0.1/callback'];
        $this->assertSame($accepted, $this->client(['redirect_uris' => $uris])->accepts($uri));
    }

    /**
     * An authorization request needs PKCE and the address of a course of this site.
     */
    public function test_authorization_request(): void {
        $good = [
            'response_type' => 'code', 'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
            'resource' => oauth::resource(12),
        ];
        $this->assertNull(oauth::request_error($good));
        $this->assertSame(12, oauth::requested_course($good['resource']));
        $bad = [
            ['response_type', 'token', 'unsupported_response_type'],
            ['code_challenge', '', 'invalid_request'],
            ['code_challenge_method', 'plain', 'invalid_request'],
            ['code_challenge_method', '', 'invalid_request'],
            ['resource', '', 'invalid_target'],
            ['resource', oauth::resource(0), 'invalid_target'],
            ['resource', oauth::resource(12) . '/3', 'invalid_target'],
            ['resource', 'https://evil.example.com/local/iacours/mcp.php/12', 'invalid_target'],
        ];
        foreach ($bad as [$name, $value, $error]) {
            $this->assertSame($error, oauth::request_error([$name => $value] + $good), "$name=$value");
        }
    }

    /**
     * The answer keeps the state of the client and names this server.
     */
    public function test_return_url(): void {
        $url = oauth::return_url(self::RETURN . '?a=1', 'x&y=é', ['code' => 'c']);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['a' => '1', 'code' => 'c', 'state' => 'x&y=é', 'iss' => oauth::issuer()], $query);
    }

    /**
     * The metadata lead from the MCP address to the token address.
     */
    public function test_metadata(): void {
        $this->assertStringContainsString(
            'resource_metadata="' . oauth::issuer() . '/.well-known/oauth-protected-resource/12"',
            oauth::challenge(12, false)
        );
        $resource = oauth::resource_metadata(12);
        $this->assertSame(oauth::resource(12), $resource['resource']);
        $this->assertSame([oauth::server_metadata()['issuer']], $resource['authorization_servers']);
    }

    /**
     * Knowing only the public selector is not enough to revoke a grant.
     */
    public function test_unknown_secret_preserves_connection(): void {
        $code = $this->code();
        $selector = substr($code, 4, 32);
        $fake = 'iao_' . $selector . '_' . str_repeat('0', 64);
        $this->assertSame(['error' => 'invalid_grant'], oauth_grant::answer([
            'grant_type' => 'authorization_code', 'code' => $fake, 'client_id' => self::CLIENT,
            'redirect_uri' => self::RETURN, 'code_verifier' => self::VERIFIER,
            'resource' => oauth::resource($this->course->id),
        ]));
        $tokens = $this->exchange($code);
        $this->assertArrayHasKey('access_token', $tokens);
    }

    /**
     * A wrong client on renewal does not revoke the valid refresh token.
     */
    public function test_invalid_refresh_preserves_connection(): void {
        $tokens = $this->exchange($this->code());
        $this->assertSame(['error' => 'invalid_grant'], $this->refresh(
            $tokens['refresh_token'],
            ['client_id' => 'https://evil.example.com/client']
        ));
        $second = $this->refresh($tokens['refresh_token']);
        $this->assertArrayHasKey('access_token', $second);
        $this->assertNotNull(oauth_grant::verify($second['access_token'], $this->course->id));
    }

    /**
     * Metadata cannot introduce an unapproved return address.
     */
    public function test_redirect_requires_administrator_approval(): void {
        set_config('oauthredirects', '', 'local_iacours');
        $this->assertNull(oauth_client::load(self::CLIENT));
    }

    /**
     * Removing an approval also stops an already issued access token.
     */
    public function test_withdrawn_redirect_approval_stops_token(): void {
        $tokens = $this->exchange($this->code());
        set_config('oauthredirects', '', 'local_iacours');
        $this->assertNull(oauth_grant::verify($tokens['access_token'], $this->course->id));
    }

    /**
     * Only the single course scope is accepted.
     */
    public function test_scope_is_validated(): void {
        $good = [
            'response_type' => 'code', 'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256', 'resource' => oauth::resource(12), 'scope' => 'course',
        ];
        $this->assertNull(oauth::request_error($good));
        $this->assertSame('invalid_scope', oauth::request_error(['scope' => 'student'] + $good));
        $this->assertSame(['error' => 'invalid_scope'], oauth_grant::answer([
            'grant_type' => 'authorization_code', 'scope' => 'student',
        ]));
    }
}
