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
 * and retries transient failures.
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

    /** @var int The number of HTTP requests made. */
    public int $requests = 0;

    /**
     * Builds the client from the plugin configuration.
     *
     * @param \stdClass|null $config The plugin configuration, or null to load it.
     * @throws moodle_exception When the base URL or token is missing.
     */
    public function __construct(?\stdClass $config = null) {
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
     * @param string $learnerid The learner UUID.
     * @return \stdClass|null The learner, or null when the endpoint returns HTTP 404.
     */
    public function get_learner(string $learnerid): ?\stdClass {
        $path = str_replace('{learnerid}', rawurlencode($learnerid), $this->learnerpath);
        $data = $this->request($this->url($path), true);

        return $data === null ? null : (object) $data;
    }

    /**
     * Follows "next" links and merges the results from every page.
     *
     * @param string $url The URL of the first page.
     * @return array The merged results.
     */
    private function get_all(string $url): array {
        $results = [];
        $pages = 0;

        while ($url !== null && $url !== '') {

            // Stop if the API never stops paging.
            if (++$pages > self::MAX_PAGES) {
                throw new moodle_exception('apitoomanypages', 'enrol_oce', '', $url);
            }

            $data = $this->request($url);

            // Read a paginated response that wraps its results.
            if (is_object($data) && property_exists($data, 'results')) {
                foreach ((array) $data->results as $row) {
                    $results[] = (object) $row;
                }
                $url = $this->resolve_next($data->next ?? null);
            } else if (is_array($data)) {

                // Read a plain list that has no wrapper.
                foreach ($data as $row) {
                    $results[] = (object) $row;
                }
                $url = null;
            } else {
                throw new moodle_exception('apibadresponse', 'enrol_oce', '', $url);
            }
        }

        return $results;
    }

    /**
     * Turns a "next" value into an absolute URL on the API host.
     *
     * The token is never sent to a host other than the base URL's host.
     *
     * @param string|null $next The value of "next".
     * @return string|null The absolute URL, or null when there is no next page.
     */
    private function resolve_next(?string $next): ?string {
        if ($next === null || $next === '') {
            return null;
        }

        $base = parse_url($this->baseurl);

        // Build an absolute URL from a relative next link.
        if (!preg_match('#^https?://#i', $next)) {
            $root = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
            return $root . '/' . ltrim($next, '/');
        }

        // An absolute next link must stay on the API host.
        $parts = parse_url($next);
        if (strcasecmp($parts['host'] ?? '', $base['host'] ?? '') !== 0) {
            throw new moodle_exception('apiforeignnext', 'enrol_oce', '', $next);
        }

        return $next;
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
            $this->requests++;

            $curl = new \curl(['ignoresecurity' => false]);
            $curl->setHeader([
                'Authorization: Bearer ' . $this->token,
                'Accept: application/json',
            ]);
            $body = $curl->get($url, [], [
                'CURLOPT_TIMEOUT' => $this->timeout,
                'CURLOPT_CONNECTTIMEOUT' => min(15, $this->timeout),
                'CURLOPT_FOLLOWLOCATION' => false,
            ]);

            $info = $curl->get_info();
            $code = (int) ($info['http_code'] ?? 0);
            $errno = $curl->get_errno();

            // Return the decoded body when the request succeeded.
            if ($errno === 0 && $code >= 200 && $code < 300) {
                $data = json_decode((string) $body);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    throw new moodle_exception('apibadjson', 'enrol_oce', '', $url, json_last_error_msg());
                }
                return $data;
            }

            // Return null when the resource was not found and the caller can handle that.
            if ($allow404 && $code === 404) {
                return null;
            }

            // Retry transient failures after a short wait.
            $transient = $errno !== 0 || $code === 429 || $code >= 500;
            if ($transient && $attempt < self::MAX_ATTEMPTS) {
                sleep($attempt * 2);
                continue;
            }

            $detail = $errno !== 0 ? $curl->error : "HTTP $code";
            throw new moodle_exception('apirequestfailed', 'enrol_oce', '',
                (object) ['url' => $url, 'detail' => $detail]);
        }
    }
}
