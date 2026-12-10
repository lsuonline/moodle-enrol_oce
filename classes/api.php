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
     * @param \Closure|null $transport A replacement for the HTTP layer, or null to use Moodle's curl class.
     * @param int $retrydelay The number of seconds to wait before the first retry.
     * @throws moodle_exception When the base URL or token is missing.
     */
    public function __construct(?\stdClass $config = null, ?\Closure $transport = null, int $retrydelay = 2) {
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
        $this->transport = $transport;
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
        $path = str_replace('{sectionid}', (string) $sectionid, $this->rosterpath);
        return $this->get_all($this->url($path));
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
        $results = [];
        $visited = [];

        while ($url !== null && $url !== '') {

            // Stop if a "next" link points back to a page that was already fetched.
            if (isset($visited[$url])) {
                throw new moodle_exception('apipaginationloop', 'enrol_oce', '', $url);
            }

            // Stop if the API never stops paging.
            if (count($visited) >= self::MAX_PAGES) {
                throw new moodle_exception('apitoomanypages', 'enrol_oce', '', $url);
            }
            $visited[$url] = true;

            $data = $this->request($url);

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
                $results[] = $row;
            }
            $url = $this->resolve_next($next);
        }

        return $results;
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
        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Accept: application/json',
        ];
        $attempt = 0;

        while (true) {
            $attempt++;
            $this->requests++;

            $response = $this->send($url, $headers);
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

            // Retry transient failures after a short wait.
            $transient = $error !== '' || $code === 429 || $code >= 500;
            if ($transient && $attempt < self::MAX_ATTEMPTS) {
                sleep($this->retrydelay * $attempt);
                continue;
            }

            throw new moodle_exception('apirequestfailed', 'enrol_oce', '',
                (object) ['url' => $url, 'detail' => $this->describe_failure($code, $error, $body)]);
        }
    }

    /**
     * Sends one GET request through the transport or Moodle's curl class.
     *
     * @param string $url The URL.
     * @param string[] $headers The request headers.
     * @return array The response, with the keys status, body and error.
     */
    private function send(string $url, array $headers): array {

        // Use the replacement transport when one was given, which is how the unit tests run.
        if ($this->transport !== null) {
            $response = ($this->transport)($url, $headers);
            return [
                'status' => (int) ($response['status'] ?? 0),
                'body' => (string) ($response['body'] ?? ''),
                'error' => (string) ($response['error'] ?? ''),
            ];
        }

        $curl = new \curl(['ignoresecurity' => false]);
        $curl->setHeader($headers);
        $body = $curl->get($url, [], [
            'CURLOPT_TIMEOUT' => $this->timeout,
            'CURLOPT_CONNECTTIMEOUT' => min(15, $this->timeout),
            'CURLOPT_FOLLOWLOCATION' => false,
            'CURLOPT_MAXFILESIZE' => self::MAX_BODY_BYTES,
        ]);

        $info = $curl->get_info();
        $errno = $curl->get_errno();

        return [
            'status' => (int) ($info['http_code'] ?? 0),
            'body' => $errno === 0 ? (string) $body : '',
            'error' => $errno === 0 ? '' : ($curl->error ?: "cURL error $errno"),
        ];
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
