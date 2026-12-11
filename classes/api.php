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

use moodle_exception;

defined('MOODLE_INTERNAL') || die();

require_once($GLOBALS['CFG']->libdir . '/filelib.php');

/**
 * Provides a thin client for the OCE Moodle web service.
 *
 * The client sends the bearer token with every request, follows "next" links across pages,
 * and retries transient failures. It only follows "next" links with the same scheme, host and
 * port as the base URL, so the token is never sent anywhere else.
 *
 * @package    enrol_oce
 * @copyright  2026 onwards LSU Online & Continuing Education
 * @author     Robert Russo
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api {

    /** @var int The maximum number of pages to follow for one list, which guards against endless paging. */
    private const MAX_PAGES = 1000;

    /** @var int The number of attempts per request when there is a network error, HTTP 429 or HTTP 5xx. */
    private const MAX_ATTEMPTS = 3;

    /** @var int The maximum number of characters of a failed response body to include in an error. */
    private const SNIPPET_LENGTH = 300;

    /** @var int The largest response body accepted, in bytes, which keeps a runaway response from exhausting memory. */
    private const MAX_BODY_BYTES = 52428800;

    /** @var int The deepest nesting accepted in a JSON response. */
    private const MAX_JSON_DEPTH = 32;

    /** @var \stdClass|null The object interpret() returns when a request should be tried again, which no decoded body can be. */
    private static ?\stdClass $retry = null;

    /** @var string The base URL, which always ends with a slash. */
    private string $baseurl;

    /** @var string The bearer token. */
    private string $token;

    /** @var int The request timeout in seconds. */
    private int $timeout;

    /** @var string The sections endpoint path. */
    private string $sectionspath;

    /** @var string The roster endpoint path, which contains {sectionid}. */
    private string $rosterpath;

    /** @var string The learner endpoint path, which contains {learnerid}. */
    private string $learnerpath;

    /** @var string The learner list endpoint path. */
    private string $learnerlistpath;

    /** @var array Extra options for Moodle's HTTP client, which the unit tests use to mock responses. */
    private array $clientoptions;

    /** @var \core\http_client|null The HTTP client, which is kept so its connections are reused. */
    private ?\core\http_client $client = null;

    /** @var \Closure|null A replacement for the HTTP layer, which the unit tests use. */
    private ?\Closure $transport;

    /** @var int The number of seconds to wait before the first retry, which doubles for each later retry. */
    private int $retrydelay;

    /** @var int The number of HTTP requests made. */
    public int $requests = 0;

    /**
     * Builds the client from the plugin configuration.
     *
     * The transport, when given, is called with the URL and the request headers and must return an
     * array with the keys status, body and error, where error is an empty string on success.
     *
     * @param \stdClass|null $config The plugin configuration, or null to load it.
     * @param \Closure|null $transport A replacement for the HTTP layer, or null to use Moodle's HTTP client.
     * @param int $retrydelay The number of seconds to wait before the first retry.
     * @param array $clientoptions Extra options for Moodle's HTTP client.
     * @throws moodle_exception When the base URL or token is missing.
     */
    public function __construct(?\stdClass $config = null, ?\Closure $transport = null, int $retrydelay = 2,
            array $clientoptions = []) {
        $config = $config ?? get_config('enrol_oce');

        // Make sure the base URL and token are set.
        if (empty($config->baseurl) || empty($config->token)) {
            throw new moodle_exception('notconfigured', 'enrol_oce');
        }

        $this->baseurl = rtrim(trim($config->baseurl), '/') . '/';
        $this->token = trim($config->token);
        $this->timeout = max(5, (int) ($config->timeout ?? 30));
        $this->sectionspath = $config->sectionsendpoint ?? 'sections/';
        $this->rosterpath = $config->rosterendpoint ?? 'sections/{sectionid}/roster/';
        $this->learnerpath = $config->learnerendpoint ?? 'learners/{learnerid}/';
        $this->learnerlistpath = $config->learnerlistendpoint ?? 'learners/';
        $this->transport = $transport;
        $this->clientoptions = $clientoptions;
        $this->retrydelay = max(0, $retrydelay);
    }

    /**
     * Fetches every section across all pages.
     *
     * @return array The list of section objects.
     */
    public function get_sections(): array {
        return $this->get_all($this->url($this->sectionspath));
    }

    /**
     * Fetches every roster entry for a section across all pages.
     *
     * @param int $sectionid The API section id.
     * @return array The list of roster entry objects.
     */
    public function get_roster(int $sectionid): array {
        $result = $this->get_rosters([$sectionid], 1)[$sectionid];
        if ($result instanceof \Throwable) {
            throw $result;
        }

        return $result;
    }

    /**
     * Fetches the rosters of many sections, with up to the given number of requests at a time.
     *
     * A section whose roster cannot be fetched gets the exception instead of its entries, so one
     * failure does not stop the others.
     *
     * @param int[] $sectionids The API section ids.
     * @param int $concurrency The largest number of requests to have open at once, which is at least 1.
     * @return array<int,array|\Throwable> The roster entry objects, or the exception, keyed by section id.
     */
    public function get_rosters(array $sectionids, int $concurrency): array {
        $urls = [];
        foreach ($sectionids as $sectionid) {
            $urls[(int) $sectionid] = $this->url(str_replace('{sectionid}', (string) (int) $sectionid, $this->rosterpath));
        }

        return $this->get_all_many($urls, $concurrency);
    }

    /**
     * Fetches every learner from the learner list endpoint across all pages.
     *
     * @return array The list of learner objects.
     */
    public function get_learners(): array {
        return $this->get_all($this->url($this->learnerlistpath));
    }

    /**
     * Fetches a single learner.
     *
     * The id must be a valid identifier, so a value such as "../admin" can never change the request path.
     *
     * @param string $learnerid The learner UUID.
     * @return \stdClass|null The learner, or null when the endpoint returns HTTP 404.
     * @throws moodle_exception When the id is not valid or the response is not a single object.
     */
    public function get_learner(string $learnerid): ?\stdClass {
        $id = clean::id($learnerid, 64);
        if ($id === null || $id === '') {
            throw new moodle_exception('apibadlearnerid', 'enrol_oce', '', clean::text($learnerid, 80));
        }

        $url = $this->url(str_replace('{learnerid}', rawurlencode($id), $this->learnerpath));
        $data = $this->request($url, true);
        if ($data === null) {
            return null;
        }
        if (!is_object($data)) {
            throw new moodle_exception('apibadresponse', 'enrol_oce', '', $url);
        }

        return $data;
    }

    /**
     * Follows "next" links and merges the results from every page.
     *
     * @param string $url The URL of the first page.
     * @return array The merged results.
     */
    private function get_all(string $url): array {
        $result = $this->get_all_many([$url], 1)[0];
        if ($result instanceof \Throwable) {
            throw $result;
        }

        return $result;
    }

    /**
     * Fetches several paginated lists at once, following each list's "next" links.
     *
     * Each round sends the current page of every unfinished list, with up to $concurrency requests open
     * at a time. A list's next page goes in the following round. A transient failure is retried in a later
     * round, after a wait that grows with each attempt, and a list that fails for good gets its exception.
     *
     * @param array<int|string,string> $urls The URL of each list's first page, keyed by any key.
     * @param int $concurrency The largest number of requests to have open at once, which is at least 1.
     * @return array<int|string,array|\Throwable> Each list's merged results, or its exception, under the same key.
     */
    private function get_all_many(array $urls, int $concurrency): array {
        $results = [];
        $lists = [];
        foreach ($urls as $key => $url) {
            $lists[$key] = (object) ['url' => $url, 'rows' => [], 'visited' => [], 'attempt' => 0];
            $this->visit($lists[$key], $url);
        }

        while ($lists) {
            $responses = $this->send_many(array_map(fn($list) => $list->url, $lists), $concurrency);

            $wait = 0;
            foreach ($responses as $key => $response) {
                $list = $lists[$key];
                $list->attempt++;
                try {
                    $data = $this->interpret($list->url, $response, $list->attempt, false);

                    // Retry a transient failure in the next round.
                    if ($data === self::retry()) {
                        $wait = max($wait, $this->retrydelay * $list->attempt);
                        continue;
                    }

                    [$rows, $next] = $this->page_rows($list->url, $data);
                    array_push($list->rows, ...$rows);

                    // Finish the list, or queue its next page for the next round.
                    $nexturl = $this->resolve_next($next);
                    if ($nexturl === null) {
                        $results[$key] = $list->rows;
                        unset($lists[$key]);
                    } else {
                        $this->visit($list, $nexturl);
                        $list->attempt = 0;
                    }
                } catch (\Throwable $e) {
                    $results[$key] = $e;
                    unset($lists[$key]);
                }
            }

            if ($wait && $lists) {
                sleep($wait);
            }
        }

        // Return the results in the order the lists were given.
        return array_replace(array_intersect_key($urls, $results), $results);
    }

    /**
     * Moves a list on to its next page, refusing a page it has already fetched or one too many pages.
     *
     * @param \stdClass $list The list, with its url and the pages it has visited.
     * @param string $url The URL of the next page.
     * @throws moodle_exception When the page was already fetched or the list has too many pages.
     */
    private function visit(\stdClass $list, string $url): void {

        // Stop if a "next" link points back to a page that was already fetched.
        if (isset($list->visited[$url])) {
            throw new moodle_exception('apipaginationloop', 'enrol_oce', '', $url);
        }

        // Stop if the API never stops paging.
        if (count($list->visited) >= self::MAX_PAGES) {
            throw new moodle_exception('apitoomanypages', 'enrol_oce', '', $url);
        }

        $list->visited[$url] = true;
        $list->url = $url;
    }

    /**
     * Reads the rows and the "next" link from one decoded page.
     *
     * @param string $url The page's URL, for errors.
     * @param mixed $data The decoded page.
     * @return array The rows, and the next link or null.
     * @throws moodle_exception When the page is not a list of objects.
     */
    private function page_rows(string $url, mixed $data): array {

        // Read a paginated response that wraps its results, or a plain list that has no wrapper.
        if (is_object($data) && property_exists($data, 'results') && is_array($data->results)) {
            $rows = $data->results;
            $next = $data->next ?? null;
            if ($next !== null && !is_string($next)) {
                throw new moodle_exception('apibadresponse', 'enrol_oce', '', $url);
            }
        } else if (is_array($data)) {
            $rows = $data;
            $next = null;
        } else {
            throw new moodle_exception('apibadresponse', 'enrol_oce', '', $url);
        }

        // Every row must be an object, because a bare string or number is not a section or roster entry.
        foreach ($rows as $row) {
            if (!is_object($row)) {
                throw new moodle_exception('apibadresponse', 'enrol_oce', '', $url);
            }
        }

        return [array_values($rows), $next];
    }

    /**
     * Turns a "next" value into an absolute URL on the API's origin.
     *
     * The token is never sent to a scheme, host or port other than the base URL's.
     *
     * @param string|null $next The value of "next".
     * @return string|null The absolute URL, or null when there is no next page.
     * @throws moodle_exception When an absolute "next" link points to another origin.
     */
    private function resolve_next(?string $next): ?string {
        $next = trim((string) $next);
        if ($next === '') {
            return null;
        }

        // A link with spaces or control characters is not a URL the API would send.
        if (preg_match('/[\x00-\x20\x7F]/', $next)) {
            throw new moodle_exception('apibadresponse', 'enrol_oce', '', 'next link with invalid characters');
        }

        // Build an absolute URL from a relative next link, keeping the base URL's scheme, host and any port as written.
        if (!preg_match('#^https?://#i', $next)) {
            $base = parse_url($this->baseurl);
            $root = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
            return $root . '/' . ltrim($next, '/');
        }

        // An absolute next link must have the same scheme, host and port as the base URL.
        if ($this->origin($next) !== $this->origin($this->baseurl)) {
            throw new moodle_exception('apiforeignnext', 'enrol_oce', '', $next);
        }

        return $next;
    }

    /**
     * Returns the scheme, host and port of a URL in a form that can be compared.
     *
     * @param string $url The URL.
     * @return string The origin, such as "https://example.com:443".
     */
    private function origin(string $url): string {
        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return "$scheme://$host:$port";
    }

    /**
     * Builds a full URL from an endpoint path.
     *
     * @param string $path A path relative to the base URL, or an absolute URL.
     * @return string The full URL.
     */
    private function url(string $path): string {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        return $this->baseurl . ltrim($path, '/');
    }

    /**
     * Sends a GET request and decodes the JSON body.
     *
     * @param string $url The URL.
     * @param bool $allow404 True to return null on HTTP 404 instead of throwing an exception.
     * @return mixed The decoded JSON as objects, or null on an allowed HTTP 404.
     * @throws moodle_exception When the request fails for any other reason.
     */
    private function request(string $url, bool $allow404 = false): mixed {
        $attempt = 0;

        while (true) {
            $attempt++;
            $data = $this->interpret($url, $this->send_many([$url], 1)[0], $attempt, $allow404);
            if ($data !== self::retry()) {
                return $data;
            }
            sleep($this->retrydelay * $attempt);
        }
    }

    /**
     * Returns the marker for a request that should be tried again.
     *
     * @return \stdClass The marker, which is the same object every time.
     */
    private static function retry(): \stdClass {
        return self::$retry ??= new \stdClass();
    }

    /**
     * Decodes one response, or decides that it should be retried.
     *
     * @param string $url The URL, for errors.
     * @param array $response The response, with the keys status, body and error.
     * @param int $attempt The attempt this response answers, starting at 1.
     * @param bool $allow404 True to return null on HTTP 404 instead of throwing an exception.
     * @return mixed The decoded JSON as objects, null on an allowed HTTP 404, or self::retry() to try again.
     * @throws moodle_exception When the request failed for good or the body is not valid JSON.
     */
    private function interpret(string $url, array $response, int $attempt, bool $allow404): mixed {
        $this->requests++;
        $code = (int) $response['status'];
        $error = (string) $response['error'];
        $body = (string) $response['body'];

        // Return the decoded body when the request succeeded.
        if ($error === '' && $code >= 200 && $code < 300) {
            if (strlen($body) > self::MAX_BODY_BYTES) {
                throw new moodle_exception('apibadresponse', 'enrol_oce', '', $url);
            }
            try {
                return json_decode($body, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new moodle_exception('apibadjson', 'enrol_oce', '', $url, $e->getMessage());
            }
        }

        // Return null when the resource was not found and the caller can handle that.
        if ($allow404 && $code === 404) {
            return null;
        }

        // Retry a network error, HTTP 429 or HTTP 5xx until the attempts run out.
        $transient = $error !== '' || $code === 429 || $code >= 500;
        if ($transient && $attempt < self::MAX_ATTEMPTS) {
            return self::retry();
        }

        throw new moodle_exception('apirequestfailed', 'enrol_oce', '',
            (object) ['url' => $url, 'detail' => $this->describe_failure($code, $error, $body)]);
    }

    /**
     * Sends GET requests, with up to $concurrency open at once, through the transport or Moodle's HTTP client.
     *
     * Moodle's HTTP client applies the site's proxy settings and blocked hosts, and keeps connections
     * open between requests. Redirects are never followed, so the token cannot leave the API's origin.
     *
     * @param array<int|string,string> $urls The URLs, keyed by any key.
     * @param int $concurrency The largest number of requests to have open at once, which is at least 1.
     * @return array<int|string,array> The responses under the same keys, each with the keys status, body and error.
     */
    private function send_many(array $urls, int $concurrency): array {
        $headers = ['Authorization' => 'Bearer ' . $this->token, 'Accept' => 'application/json'];

        // Use the replacement transport when one was given, which is how the unit tests run.
        if ($this->transport !== null) {
            $responses = [];
            foreach ($urls as $key => $url) {
                $response = ($this->transport)($url, [
                    'Authorization: ' . $headers['Authorization'],
                    'Accept: ' . $headers['Accept'],
                ]);
                $responses[$key] = [
                    'status' => (int) ($response['status'] ?? 0),
                    'body' => (string) ($response['body'] ?? ''),
                    'error' => (string) ($response['error'] ?? ''),
                ];
            }
            return $responses;
        }

        $this->client ??= new \core\http_client([
            'timeout' => $this->timeout,
            'connect_timeout' => min(15, $this->timeout),
            'allow_redirects' => false,
            'http_errors' => false,
            'curl' => [CURLOPT_MAXFILESIZE => self::MAX_BODY_BYTES],
        ] + $this->clientoptions);

        $responses = [];
        $requests = function() use ($urls, $headers) {
            foreach ($urls as $key => $url) {
                yield $key => fn() => $this->client->getAsync($url, ['headers' => $headers]);
            }
        };
        $pool = new \GuzzleHttp\Pool($this->client, $requests(), [
            'concurrency' => max(1, $concurrency),
            'fulfilled' => function(\Psr\Http\Message\ResponseInterface $response, $key) use (&$responses): void {
                $responses[$key] = ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody(), 'error' => ''];
            },
            'rejected' => function($reason, $key) use (&$responses): void {
                $message = $reason instanceof \Throwable ? $reason->getMessage() : 'Request failed';
                $responses[$key] = ['status' => 0, 'body' => '', 'error' => $message ?: 'Request failed'];
            },
        ]);
        $pool->promise()->wait();

        // Return the responses in the order the URLs were given.
        return array_replace(array_intersect_key($urls, $responses), $responses);
    }

    /**
     * Describes a failed request with its status and the start of the response body.
     *
     * @param int $code The HTTP status code.
     * @param string $error The transport error, or an empty string.
     * @param string $body The response body.
     * @return string The description.
     */
    private function describe_failure(int $code, string $error, string $body): string {
        if ($error !== '') {
            return $error;
        }

        $snippet = \core_text::substr(trim(preg_replace('/\s+/', ' ', $body) ?? ''), 0, self::SNIPPET_LENGTH);

        return $snippet === '' ? "HTTP $code" : "HTTP $code: $snippet";
    }
}
