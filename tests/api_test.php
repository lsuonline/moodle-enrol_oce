<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace enrol_oce;

/**
 * Tests the API client with a fake transport, so no request leaves the test.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \enrol_oce\api
 */
#[\PHPUnit\Framework\Attributes\CoversClass(api::class)]
final class api_test extends \basic_testcase {

    /** @var string The base URL used by every test. */
    private const BASE = 'https://api.example.com/api/moodle/v1/';

    /**
     * Builds a client whose requests are answered by the given function.
     *
     * @param \Closure $transport The fake transport.
     * @return api The client.
     */
    private function client(\Closure $transport): api {
        $config = (object) ['baseurl' => self::BASE, 'token' => 'secret-token'];
        return new api($config, $transport, 0);
    }

    /**
     * Builds a successful JSON response.
     *
     * @param mixed $data The data to encode.
     * @return array The response.
     */
    private static function ok(mixed $data): array {
        return ['status' => 200, 'body' => json_encode($data), 'error' => ''];
    }

    /**
     * Checks that every page is fetched with the bearer token and the results are merged in order.
     */
    public function test_get_sections_follows_absolute_and_relative_next_links(): void {
        $calls = [];
        $client = $this->client(function(string $url, array $headers) use (&$calls): array {
            $calls[] = ['url' => $url, 'headers' => $headers];
            return match ($url) {
                self::BASE . 'sections/' => self::ok([
                    'next' => self::BASE . 'sections/?page=2', 'results' => [['id' => 79]],
                ]),
                self::BASE . 'sections/?page=2' => self::ok([
                    'next' => '/api/moodle/v1/sections/?page=3', 'results' => [['id' => 99]],
                ]),
                self::BASE . 'sections/?page=3' => self::ok(['next' => null, 'results' => [['id' => 100]]]),
                default => ['status' => 404, 'body' => '', 'error' => ''],
            };
        });

        $sections = $client->get_sections();

        $this->assertSame([79, 99, 100], array_map(fn($s) => $s->id, $sections));
        $this->assertCount(3, $calls);
        $this->assertContains('Authorization: Bearer secret-token', $calls[0]['headers']);
        $this->assertContains('Accept: application/json', $calls[0]['headers']);
    }

    /**
     * Checks that a cursor link, in the form the OCE API sends, is followed with its encoding untouched.
     */
    public function test_cursor_next_link_keeps_its_encoding(): void {
        $calls = [];
        $client = $this->client(function(string $url) use (&$calls): array {
            $calls[] = $url;
            return match ($url) {
                self::BASE . 'sections/' => self::ok([
                    'next' => '/api/moodle/v1/sections/?cursor=cD05OTI%3D', 'previous' => null, 'results' => [['id' => 79]],
                ]),
                self::BASE . 'sections/?cursor=cD05OTI%3D' => self::ok([
                    'next' => null, 'previous' => '/api/moodle/v1/sections/', 'results' => [['id' => 993]],
                ]),
                default => ['status' => 404, 'body' => '', 'error' => ''],
            };
        });

        $this->assertSame([79, 993], array_map(fn($s) => $s->id, $client->get_sections()));
        $this->assertSame([self::BASE . 'sections/', self::BASE . 'sections/?cursor=cD05OTI%3D'], $calls);
    }

    /**
     * Provides "next" links that point to a different origin than the base URL.
     *
     * @return array The test cases.
     */
    public static function foreign_next_provider(): array {
        return [
            'another host' => ['https://evil.example.com/api/moodle/v1/sections/?page=2'],
            'another port' => ['https://api.example.com:8443/api/moodle/v1/sections/?page=2'],
            'another scheme' => ['http://api.example.com/api/moodle/v1/sections/?page=2'],
        ];
    }

    /**
     * Checks that a "next" link to another scheme, host or port is refused, so the token stays with the API.
     *
     * @dataProvider foreign_next_provider
     * @param string $next The foreign "next" link.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreign_next_provider')]
    public function test_foreign_next_link_is_refused(string $next): void {
        $calls = 0;
        $client = $this->client(function(string $url) use (&$calls, $next): array {
            $calls++;
            return self::ok(['next' => $next, 'results' => [['id' => 79]]]);
        });

        try {
            $client->get_sections();
            $this->fail('A foreign next link was followed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('apiforeignnext', $e->errorcode);
        }
        $this->assertSame(1, $calls);
    }

    /**
     * Checks that a "next" link pointing back to an earlier page stops paging.
     */
    public function test_pagination_loop_is_detected(): void {
        $client = $this->client(fn(string $url): array => self::ok([
            'next' => self::BASE . 'sections/', 'results' => [['id' => 79]],
        ]));

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('pointed back to a page already fetched');
        $client->get_sections();
    }

    /**
     * Checks that the roster and learner placeholders are filled in, and that a missing learner returns null.
     */
    public function test_roster_and_learner_endpoints(): void {
        $urls = [];
        $client = $this->client(function(string $url) use (&$urls): array {
            $urls[] = $url;
            if (str_contains($url, '/roster/')) {
                return self::ok(['next' => null, 'results' => [['id' => 'abc-123', 'status' => 'enrolled']]]);
            }
            if (str_contains($url, '/learners/abc-123/')) {
                return self::ok(['id' => 'abc-123', 'email' => 'a@example.com']);
            }
            return ['status' => 404, 'body' => '{"detail":"Not found."}', 'error' => ''];
        });

        $this->assertSame('abc-123', $client->get_roster(79)[0]->id);
        $this->assertSame('a@example.com', $client->get_learner('abc-123')->email);
        $this->assertNull($client->get_learner('missing'));
        $this->assertSame(self::BASE . 'sections/79/roster/', $urls[0]);
        $this->assertSame(self::BASE . 'learners/abc-123/', $urls[1]);
    }

    /**
     * Checks that a server error is retried and that a later success is returned.
     */
    public function test_transient_failure_is_retried(): void {
        $calls = 0;
        $client = $this->client(function() use (&$calls): array {
            $calls++;
            return $calls === 1
                ? ['status' => 503, 'body' => 'Busy', 'error' => '']
                : self::ok(['next' => null, 'results' => [['id' => 79]]]);
        });

        $this->assertCount(1, $client->get_sections());
        $this->assertSame(2, $client->requests);
    }

    /**
     * Checks that a failed request names the status and the start of the response body.
     */
    public function test_failure_message_includes_status_and_body(): void {
        $client = $this->client(fn(): array => ['status' => 401, 'body' => '{"detail": "Invalid token."}', 'error' => '']);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('HTTP 401: {"detail": "Invalid token."}');
        $client->get_sections();
    }

    /**
     * Checks that a client without a base URL or token cannot be built.
     */
    public function test_missing_configuration_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        new api((object) ['baseurl' => self::BASE, 'token' => ''], fn(): array => self::ok([]));
    }
}
