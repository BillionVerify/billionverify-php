<?php

declare(strict_types=1);

namespace BillionVerify;

use BillionVerify\Exception\AuthenticationException;
use BillionVerify\Exception\BillionVerifyException;
use BillionVerify\Exception\InsufficientCreditsException;
use BillionVerify\Exception\NotFoundException;
use BillionVerify\Exception\RateLimitException;
use BillionVerify\Exception\TimeoutException;
use BillionVerify\Exception\ValidationException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

class Client
{
    public const VERSION = '1.1.0';

    private const DEFAULT_BASE_URL = 'https://api.billionverify.com/v1';
    private const DEFAULT_TIMEOUT = 30;
    private const DEFAULT_RETRIES = 3;
    private const USER_AGENT = 'billionverify-php/' . self::VERSION;
    private const MAX_BATCH_EMAILS = 50;
    private const MAX_REDIRECTS = 5;
    private const RETRYABLE_STATUSES = [429, 500, 502, 503];
    private const REDIRECT_STATUSES = [301, 302, 303, 307, 308];
    private const FILE_JOB_DONE = ['completed', 'completed_with_warning', 'failed', 'cancelled', 'paused'];
    private const DOMAIN_SEARCH_DONE = ['completed', 'completed_with_warning', 'failed'];

    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private int $retries;
    private HttpClient $httpClient;
    /** @var callable(int): void */
    private $sleeper;

    /**
     * @param string $apiKey Your BillionVerify API key
     * @param string|null $baseUrl Defaults to https://api.billionverify.com/v1 ("/v1" is added when missing)
     * @param int $timeout Seconds per request
     * @param int $retries Total attempts for 429, 500, 502 and 503 responses
     * @param callable(int): void|null $sleeper Called with the seconds to wait between attempts; replace it in tests
     */
    public function __construct(
        string $apiKey,
        ?string $baseUrl = null,
        int $timeout = self::DEFAULT_TIMEOUT,
        int $retries = self::DEFAULT_RETRIES,
        ?callable $sleeper = null
    ) {
        if (trim($apiKey) === '') {
            throw new AuthenticationException('API key is required');
        }

        $base = rtrim($baseUrl ?? self::DEFAULT_BASE_URL, '/');
        if (!str_ends_with($base, '/v1')) {
            $base .= '/v1';
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = $base . '/';
        $this->timeout = $timeout;
        $this->retries = max(1, $retries);
        $this->sleeper = $sleeper ?? static function (int $seconds): void {
            sleep($seconds);
        };

        // The headers, the API key among them, are added per request (see execute()), never as
        // defaults of this client, so a request to any other host can not carry the key by accident.
        $this->httpClient = new HttpClient(['timeout' => $this->timeout]);
    }

    // ------------------------------------------------------------------
    // HTTP plumbing
    // ------------------------------------------------------------------

    /**
     * Sends a request and returns the decoded JSON body (null for an empty body or 204).
     *
     * @param array<string, mixed>|callable(): array<string, mixed> $options Guzzle options, or a factory called for every attempt
     * @throws BillionVerifyException
     */
    private function request(string $method, string $path, ?array $body = null, array|callable $options = []): ?array
    {
        if ($body !== null) {
            $options = is_callable($options) ? $options : array_merge($options, ['json' => $body]);
        }

        $response = $this->execute($method, $this->baseUrl . $path, $options);
        $status = $response->getStatusCode();
        $contents = (string) $response->getBody();
        if ($status === 204 || trim($contents) === '') {
            return null;
        }

        $decoded = json_decode($contents, true);
        if (!is_array($decoded)) {
            throw new BillionVerifyException('Invalid JSON in the response', 'INVALID_RESPONSE', $status);
        }

        return $decoded;
    }

    /**
     * One HTTP exchange with retries. Returns a successful (or redirect) response and throws for
     * every error status.
     *
     * @param array<string, mixed>|callable(): array<string, mixed> $options
     * @throws BillionVerifyException
     */
    private function execute(string $method, string $url, array|callable $options = [], bool $auth = true): ResponseInterface
    {
        for ($attempt = 1; ; $attempt++) {
            $current = is_callable($options) ? $options() : $options;
            $current['http_errors'] = false;
            $current['headers']['User-Agent'] = self::USER_AGENT;
            $current['headers']['Accept'] = 'application/json';
            if ($auth) {
                $current['headers']['BV-API-KEY'] = $this->apiKey;
            }

            try {
                $response = $this->httpClient->request($method, $url, $current);
            } catch (ConnectException $e) {
                $message = self::cleanMessage($e->getMessage());
                if (stripos($message, 'timed out') !== false) {
                    throw new TimeoutException('Request timed out: ' . $message);
                }
                throw new BillionVerifyException('Network error: ' . $message, 'NETWORK_ERROR', 0);
            } catch (GuzzleException $e) {
                throw new BillionVerifyException('Network error: ' . self::cleanMessage($e->getMessage()), 'NETWORK_ERROR', 0);
            }

            $status = $response->getStatusCode();
            if ($status < 400) {
                return $response;
            }
            if (in_array($status, self::RETRYABLE_STATUSES, true) && $attempt < $this->retries) {
                $retryAfter = (int) $response->getHeaderLine('Retry-After');
                $wait = $status === 429 && $retryAfter > 0 ? $retryAfter : 2 ** $attempt;
                ($this->sleeper)((int) $wait);
                continue;
            }

            throw $this->errorFor($response);
        }
    }

    private function errorFor(ResponseInterface $response): BillionVerifyException
    {
        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true);
        $data = is_array($data) ? $data : [];
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];

        $message = (string) ($error['message'] ?? $data['message'] ?? $response->getReasonPhrase() ?: "HTTP {$status}");
        $code = (string) ($error['code'] ?? 'UNKNOWN_ERROR');
        $details = $error['details'] ?? $error['description'] ?? null;
        if ($details !== null && !is_string($details)) {
            $details = json_encode($details);
        }

        return match ($status) {
            400 => new ValidationException($message, $details),
            401 => new AuthenticationException($message),
            402 => new InsufficientCreditsException($message),
            404 => new NotFoundException($message),
            429 => new RateLimitException($message, (int) $response->getHeaderLine('Retry-After')),
            default => new BillionVerifyException($message, $code, $status, $details),
        };
    }

    /**
     * GET that returns the body and follows redirects itself: results are served from a pre-signed
     * storage URL, and the API key is sent only to the API's own origin.
     *
     * @param array<string, string> $query
     * @throws BillionVerifyException
     */
    private function download(string $path, array $query = []): string
    {
        $url = $this->baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }
        $origin = new Uri($this->baseUrl);
        $current = new Uri($url);
        $auth = true;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->execute('GET', (string) $current, ['allow_redirects' => false], $auth);
            $status = $response->getStatusCode();

            if (in_array($status, self::REDIRECT_STATUSES, true)) {
                $location = $response->getHeaderLine('Location');
                if ($location === '') {
                    throw new BillionVerifyException('Redirect without a Location header', 'INVALID_RESPONSE', $status);
                }
                $next = UriResolver::resolve($current, new Uri($location));
                $auth = $auth && self::sameOrigin($next, $origin);
                $current = $next;
                continue;
            }

            return (string) $response->getBody();
        }

        throw new BillionVerifyException('Too many redirects', 'TOO_MANY_REDIRECTS', 0);
    }

    private static function sameOrigin(UriInterface $a, UriInterface $b): bool
    {
        $port = static fn (UriInterface $u): int => $u->getPort() ?? ($u->getScheme() === 'https' ? 443 : 80);

        return $a->getScheme() === $b->getScheme()
            && strtolower($a->getHost()) === strtolower($b->getHost())
            && $port($a) === $port($b);
    }

    /** Removes the query string and fragment from every URL in an error message (pre-signed URLs carry secrets). */
    private static function cleanMessage(string $message): string
    {
        return (string) preg_replace('~(https?://[^\s?#"\')]+)[?#][^\s"\')]*~', '$1', $message);
    }

    /**
     * Builds the multipart parts for an upload; called again for every attempt so the file is read from the start.
     *
     * @param array<string, string|null> $fields
     * @return callable(): array<string, mixed>
     */
    private function multipartFor(string $filePath, array $fields): callable
    {
        if (!is_file($filePath)) {
            throw new ValidationException("File not found: {$filePath}");
        }

        return static function () use ($filePath, $fields): array {
            $parts = [[
                'name' => 'file',
                'contents' => fopen($filePath, 'r'),
                'filename' => basename($filePath),
            ]];
            foreach ($fields as $name => $value) {
                if ($value !== null) {
                    $parts[] = ['name' => $name, 'contents' => $value];
                }
            }

            return ['multipart' => $parts];
        };
    }

    private static function flag(?bool $value): ?string
    {
        return $value === null ? null : ($value ? 'true' : 'false');
    }

    /** @param array<string, mixed> $values */
    private static function compact(array $values): array
    {
        return array_filter($values, static fn ($v) => $v !== null);
    }

    private static function id(string $id): string
    {
        if ($id === '') {
            throw new ValidationException('id is required');
        }

        return rawurlencode($id);
    }

    private function pause(int $seconds): void
    {
        ($this->sleeper)($seconds);
    }

    // ------------------------------------------------------------------
    // Verification
    // ------------------------------------------------------------------

    /**
     * Verify a single email address. Switches left as null are not sent, so the server default applies.
     *
     * @param string $email The email address to verify
     * @param bool|null $checkSmtp Force SMTP checking on or off for this request
     * @param bool|null $forceRefresh Skip every cache and verify live (a credit is always used)
     * @param bool|null $includeDomainReputation Also fetch the MX IP reputation for cached results
     * @return array The response: `data` holds the verification result
     * @throws BillionVerifyException
     */
    public function verify(
        string $email,
        ?bool $checkSmtp = null,
        ?bool $forceRefresh = null,
        ?bool $includeDomainReputation = null
    ): array {
        $payload = self::compact([
            'email' => $email,
            'check_smtp' => $checkSmtp,
            'force_refresh' => $forceRefresh,
            'include_domain_reputation' => $includeDomainReputation,
        ]);

        return $this->request('POST', 'verify/single', $payload) ?? [];
    }

    /**
     * Verify up to 50 email addresses in a single synchronous request.
     *
     * The response's `data` holds `results`, the totals, `retryable_emails`, `deferred_emails`,
     * `retry_after_seconds` and `deliverability_buckets` (strict_deliverable, usable_with_catchall,
     * not_deliverable, unknown, anti_verified, transient_failure).
     *
     * @param array $emails Array of email addresses (max 50)
     * @throws BillionVerifyException
     */
    public function verifyBatch(
        array $emails,
        ?bool $checkSmtp = null,
        ?bool $forceRefresh = null,
        ?bool $includeDomainReputation = null
    ): array {
        if (count($emails) > self::MAX_BATCH_EMAILS) {
            throw new ValidationException('Maximum 50 emails per batch request. For larger lists, use uploadFile().');
        }

        $payload = self::compact([
            'emails' => array_values($emails),
            'check_smtp' => $checkSmtp,
            'force_refresh' => $forceRefresh,
            'include_domain_reputation' => $includeDomainReputation,
        ]);

        return $this->request('POST', 'verify/bulk', $payload) ?? [];
    }

    /**
     * Free lookup against the disposable-domain table (POST). Uses no credits.
     *
     * @throws BillionVerifyException
     */
    public function checkDisposable(string $email): array
    {
        return $this->request('POST', 'verify/disposable', ['email' => $email]) ?? [];
    }

    /**
     * Same as checkDisposable() with the address in the query string (GET).
     *
     * @throws BillionVerifyException
     */
    public function checkDisposableViaQuery(string $email): array
    {
        return $this->request('GET', 'verify/disposable', null, ['query' => ['email' => $email]]) ?? [];
    }

    // ------------------------------------------------------------------
    // File verification
    // ------------------------------------------------------------------

    /**
     * Upload a file for asynchronous batch verification (CSV, XLSX or TXT).
     *
     * @param string $filePath Path to the file containing email addresses
     * @param bool|null $checkSmtp Force SMTP checking on or off for this file (null: not sent)
     * @param string|null $emailColumn Column name containing email addresses (auto-detected if null)
     * @param bool $preserveOriginal Keep original columns in result file
     * @return array The response: `data.task_id` identifies the job
     * @throws BillionVerifyException
     */
    public function uploadFile(
        string $filePath,
        ?bool $checkSmtp = null,
        ?string $emailColumn = null,
        bool $preserveOriginal = true
    ): array {
        $options = $this->multipartFor($filePath, [
            'check_smtp' => self::flag($checkSmtp),
            'email_column' => $emailColumn,
            'preserve_original' => self::flag($preserveOriginal),
        ]);

        return $this->request('POST', 'verify/file', null, $options) ?? [];
    }

    /**
     * Get the status of a file verification job.
     *
     * @param string $jobId The job ID (`task_id`) returned from file upload
     * @param int $timeout Long-polling timeout in seconds (0-90; larger values are sent as 90). The server returns as
     *                     soon as the job is completed, completed_with_warning, failed, cancelled or paused.
     * @return array The response: `data` has `status`, `file_name`, `progress`, the counts and `deliverability_buckets`
     * @throws BillionVerifyException
     */
    public function getFileJobStatus(string $jobId, int $timeout = 0): array
    {
        $options = [];
        if ($timeout > 0) {
            $timeout = min($timeout, 90);
            $options = ['query' => ['timeout' => $timeout], 'timeout' => $this->timeout + $timeout];
        }

        return $this->request('GET', 'verify/file/' . self::id($jobId), null, $options) ?? [];
    }

    /**
     * One page of file jobs, newest first: `data` has `items`, `has_more` and `next_cursor`.
     * Pass `next_cursor` as `$cursor` while `has_more` is true.
     *
     * @param int|null $limit 1-100 (server default 20)
     * @param string|null $status Only jobs in this status, for example 'completed'
     * @throws BillionVerifyException
     */
    public function listFileJobs(?int $limit = null, ?string $status = null, ?string $cursor = null): array
    {
        $query = self::compact(['limit' => $limit, 'status' => $status, 'cursor' => $cursor]);

        return $this->request('GET', 'verify/file', null, $query === [] ? [] : ['query' => $query]) ?? [];
    }

    /**
     * Download verification results for a completed file job as CSV.
     *
     * Multiple filters can be combined (OR logic). The result file is served from a pre-signed storage
     * URL; the redirect is followed here and the API key is not sent to that host.
     *
     * @return string CSV content
     * @throws BillionVerifyException
     */
    public function getFileJobResults(
        string $jobId,
        ?bool $valid = null,
        ?bool $invalid = null,
        ?bool $catchall = null,
        ?bool $role = null,
        ?bool $unknown = null,
        ?bool $disposable = null,
        ?bool $risky = null
    ): string {
        $filters = [];
        foreach (compact('valid', 'invalid', 'catchall', 'role', 'unknown', 'disposable', 'risky') as $name => $on) {
            if ($on === true) {
                $filters[$name] = 'true';
            }
        }

        return $this->download('verify/file/' . self::id($jobId) . '/results', $filters);
    }

    /**
     * Wait until a file job has ended (completed, completed_with_warning, failed, cancelled) or is paused.
     *
     * @param int $pollInterval Seconds between polls (default: 5)
     * @param int $maxWait Maximum wait in seconds (default: 600)
     * @return array Final job status response
     * @throws TimeoutException when the job is still running after $maxWait
     * @throws BillionVerifyException
     */
    public function waitForFileJobCompletion(string $jobId, int $pollInterval = 5, int $maxWait = 600): array
    {
        $deadline = time() + $maxWait;

        while (true) {
            $response = $this->getFileJobStatus($jobId);
            $status = $response['data']['status'] ?? $response['status'] ?? null;

            if (in_array($status, self::FILE_JOB_DONE, true)) {
                return $response;
            }
            if (time() >= $deadline) {
                throw new TimeoutException("File job {$jobId} did not complete within {$maxWait} seconds");
            }

            $this->pause($pollInterval);
        }
    }

    /**
     * Resume a paused file verification job. Returns the job status response.
     *
     * @throws BillionVerifyException
     */
    public function resumeJob(string $jobId): array
    {
        return $this->request('POST', 'jobs/' . self::id($jobId) . '/resume') ?? [];
    }

    // ------------------------------------------------------------------
    // Account
    // ------------------------------------------------------------------

    /**
     * Get current credit balance.
     *
     * @throws BillionVerifyException
     */
    public function getCredits(): array
    {
        return $this->request('GET', 'credits') ?? [];
    }

    // ------------------------------------------------------------------
    // Webhooks
    // ------------------------------------------------------------------

    /**
     * Create a new webhook. The response's `data.secret` is returned only now: store it.
     *
     * @param string $url The HTTPS webhook URL
     * @param array $events Any of 'file.completed', 'file.failed', 'domain_search.completed' and
     *                      'domain_search.batch_completed'
     * @throws BillionVerifyException
     */
    public function createWebhook(string $url, array $events): array
    {
        return $this->request('POST', 'webhooks', ['url' => $url, 'events' => array_values($events)]) ?? [];
    }

    /**
     * List all webhooks. The response's `data.webhooks` is the list.
     *
     * @throws BillionVerifyException
     */
    public function listWebhooks(): array
    {
        return $this->request('GET', 'webhooks') ?? [];
    }

    /**
     * Delete a webhook.
     *
     * @throws BillionVerifyException
     */
    public function deleteWebhook(string $webhookId): void
    {
        $this->request('DELETE', 'webhooks/' . self::id($webhookId));
    }

    /**
     * Verify a webhook delivery: the signature is an HMAC-SHA256 of "{timestamp}.{raw body}" sent as
     * `X-Webhook-Signature: sha256=<hex>`, with the time in `X-Webhook-Timestamp`.
     *
     * @param string $payload The raw request body, exactly as received
     * @param string $signature The X-Webhook-Signature header
     * @param string $timestamp The X-Webhook-Timestamp header (Unix seconds)
     * @param string $secret The secret returned when the webhook was created
     * @param int $tolerance Largest accepted age in seconds, either direction; 0 skips the time check
     * @param int|null $now The current Unix time (for tests)
     */
    public static function verifyWebhookDelivery(
        string $payload,
        string $signature,
        string $timestamp,
        string $secret,
        int $tolerance = 300,
        ?int $now = null
    ): bool {
        if (trim($secret) === '' || preg_match('/^\d{1,12}$/', $timestamp) !== 1) {
            return false;
        }
        if ($tolerance > 0 && abs(($now ?? time()) - (int) $timestamp) > $tolerance) {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
        $given = trim($signature);
        if (!str_starts_with($given, 'sha256=')) {
            $given = 'sha256=' . $given;
        }

        return hash_equals($expected, $given);
    }

    /**
     * Verify a webhook signature computed over the body alone.
     *
     * The server signs "{timestamp}.{raw body}" (see verifyWebhookDelivery()), so this check does not
     * match real deliveries; use verifyWebhookDelivery() instead.
     *
     * @param string $payload The raw request body
     * @param string $signature The signature from the request header
     * @param string $secret Your webhook secret
     */
    public static function verifyWebhookSignature(string $payload, string $signature, string $secret): bool
    {
        if (trim($secret) === '') {
            return false;
        }
        $expectedSignature = 'sha256=' . hash_hmac('sha256', $payload, $secret);

        return hash_equals($expectedSignature, $signature);
    }

    // ------------------------------------------------------------------
    // Domain search (email finder)
    // ------------------------------------------------------------------

    /**
     * Start a domain search: the emails published on a company's site, each verified. 5 credits per
     * returned email; `$maxEmails` (1-200) caps the bill. Asynchronous: poll with getDomainSearch().
     *
     * @param int|null $maxPages Crawl the sitemap up to this many pages instead of the default two passes
     * @throws BillionVerifyException
     */
    public function createDomainSearch(
        string $domain,
        int $maxEmails,
        ?bool $includeRoleBased = null,
        ?int $maxPages = null
    ): array {
        self::checkMaxEmails($maxEmails);

        $payload = self::compact([
            'domain' => $domain,
            'max_emails' => $maxEmails,
            'include_role_based' => $includeRoleBased,
            'max_pages' => $maxPages,
        ]);

        return $this->request('POST', 'domain/search', $payload) ?? [];
    }

    /**
     * Status and, once finished, the result of a domain search.
     *
     * @throws BillionVerifyException
     */
    public function getDomainSearch(string $searchId): array
    {
        return $this->request('GET', 'domain/search/' . self::id($searchId)) ?? [];
    }

    /**
     * Wait until a domain search is completed, completed_with_warning or failed.
     *
     * @throws TimeoutException when it is still running after $maxWait
     * @throws BillionVerifyException
     */
    public function waitForDomainSearch(string $searchId, int $pollInterval = 5, int $maxWait = 600): array
    {
        $deadline = time() + $maxWait;

        while (true) {
            $response = $this->getDomainSearch($searchId);
            $status = $response['data']['status'] ?? $response['status'] ?? null;

            if (in_array($status, self::DOMAIN_SEARCH_DONE, true)) {
                return $response;
            }
            if (time() >= $deadline) {
                throw new TimeoutException("Domain search {$searchId} did not finish within {$maxWait} seconds");
            }

            $this->pause($pollInterval);
        }
    }

    /**
     * Upload a CSV of domains for a batch domain search.
     *
     * @param int|null $maxEmails Emails per domain, 1-200 (server default: 200)
     * @param array<string, string>|string|null $columnMap Which CSV column holds the domain, e.g. ['domain' => 'Company Website']
     * @throws BillionVerifyException
     */
    public function createDomainSearchBatch(
        string $filePath,
        ?int $maxEmails = null,
        ?bool $includeRoleBased = null,
        ?int $maxPages = null,
        array|string|null $columnMap = null
    ): array {
        if ($maxEmails !== null) {
            self::checkMaxEmails($maxEmails);
        }

        $options = $this->multipartFor($filePath, [
            'max_emails' => $maxEmails === null ? null : (string) $maxEmails,
            'include_role_based' => self::flag($includeRoleBased),
            'max_pages' => $maxPages === null ? null : (string) $maxPages,
            'column_map' => is_array($columnMap) ? json_encode($columnMap) : $columnMap,
        ]);

        return $this->request('POST', 'domain/search/batch', null, $options) ?? [];
    }

    /**
     * One page of batches: `data` has `items`, `has_more` and `next_cursor`.
     *
     * @throws BillionVerifyException
     */
    public function listDomainSearchBatches(?int $limit = null, ?string $status = null, ?string $cursor = null): array
    {
        $query = self::compact(['limit' => $limit, 'status' => $status, 'cursor' => $cursor]);

        return $this->request('GET', 'domain/search/batch', null, $query === [] ? [] : ['query' => $query]) ?? [];
    }

    /**
     * Status and progress of a batch domain search.
     *
     * @throws BillionVerifyException
     */
    public function getDomainSearchBatch(string $batchId): array
    {
        return $this->request('GET', 'domain/search/batch/' . self::id($batchId)) ?? [];
    }

    /**
     * The results CSV of a finished batch (one row per returned email). The API answers 409 until the batch has ended.
     *
     * @throws BillionVerifyException
     */
    public function downloadDomainSearchBatchResults(string $batchId): string
    {
        return $this->download('domain/search/batch/' . self::id($batchId) . '/results');
    }

    private static function checkMaxEmails(int $maxEmails): void
    {
        if ($maxEmails < 1 || $maxEmails > 200) {
            throw new ValidationException('maxEmails must be between 1 and 200');
        }
    }

    // ------------------------------------------------------------------
    // Health
    // ------------------------------------------------------------------

    /**
     * Health check endpoint. No authentication is sent.
     *
     * @param string|null $baseUrl Optional base URL (defaults to https://api.billionverify.com)
     * @return array Health status with 'status' and 'time' fields
     */
    public static function healthCheck(?string $baseUrl = null): array
    {
        $root = rtrim($baseUrl ?? 'https://api.billionverify.com', '/');
        if (str_ends_with($root, '/v1')) {
            $root = substr($root, 0, -3);
        }

        $client = new HttpClient([
            'timeout' => 10,
            'headers' => [
                'User-Agent' => self::USER_AGENT,
            ],
        ]);

        try {
            $response = $client->request('GET', $root . '/health');
            $decoded = json_decode((string) $response->getBody(), true);

            return is_array($decoded) ? $decoded : ['status' => 'error', 'message' => 'Invalid JSON in the response'];
        } catch (\Exception $e) {
            return [
                'status' => 'error',
                'message' => self::cleanMessage($e->getMessage()),
            ];
        }
    }
}
