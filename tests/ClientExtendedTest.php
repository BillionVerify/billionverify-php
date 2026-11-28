<?php

declare(strict_types=1);

namespace BillionVerify\Tests;

use BillionVerify\Client;
use BillionVerify\Exception\AuthenticationException;
use BillionVerify\Exception\BillionVerifyException;
use BillionVerify\Exception\NotFoundException;
use BillionVerify\Exception\RateLimitException;
use BillionVerify\Exception\TimeoutException;
use BillionVerify\Exception\ValidationException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use ReflectionClass;

class ClientExtendedTest extends TestCase
{
    private const BASE = 'https://api.billionverify.com/v1/';

    /** @var array<int, array{request: RequestInterface}> */
    private array $history = [];
    /** @var int[] */
    private array $sleeps = [];

    private function client(array $responses, int $retries = 3): Client
    {
        $this->history = [];
        $this->sleeps = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        $client = new Client('test-key', null, 30, $retries, function (int $s): void {
            $this->sleeps[] = $s;
        });
        $property = (new ReflectionClass($client))->getProperty('httpClient');
        $property->setValue($client, new HttpClient(['handler' => $stack]));

        return $client;
    }

    private static function ok(array $data, int $status = 200, array $headers = []): Response
    {
        return new Response($status, $headers, json_encode(['success' => true, 'code' => '0', 'message' => 'Success', 'data' => $data]));
    }

    private static function failure(int $status, string $code, string $message, array $headers = []): Response
    {
        return new Response($status, $headers, json_encode(['success' => false, 'error' => ['code' => $code, 'message' => $message]]));
    }

    private function request(int $i = 0): RequestInterface
    {
        return $this->history[$i]['request'];
    }

    private function json(int $i = 0): array
    {
        return json_decode((string) $this->request($i)->getBody(), true);
    }

    // ---------------------------------------------------------------- basics

    public function testEveryRequestCarriesTheBvApiKeyHeaderOnly(): void
    {
        $client = $this->client([self::ok(['email' => 'a@b.co', 'status' => 'valid'])]);
        $client->verify('a@b.co');

        $req = $this->request();
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame(self::BASE . 'verify/single', (string) $req->getUri());
        $this->assertSame('test-key', $req->getHeaderLine('BV-API-KEY'));
        $this->assertFalse($req->hasHeader('EV-API-KEY'));
        $this->assertStringStartsWith('billionverify-php/', $req->getHeaderLine('User-Agent'));
        $this->assertStringStartsWith('application/json', $req->getHeaderLine('Content-Type'));
    }

    public function testVerifySendsOnlyWhatIsGiven(): void
    {
        $client = $this->client([self::ok([]), self::ok([])]);
        $client->verify('a@b.co');
        $client->verify('a@b.co', false, true, true);

        $this->assertSame(['email' => 'a@b.co'], $this->json(0));
        $this->assertSame(
            ['email' => 'a@b.co', 'check_smtp' => false, 'force_refresh' => true, 'include_domain_reputation' => true],
            $this->json(1)
        );
    }

    public function testVerifyBatchSendsOptionsAndRejectsMoreThanFifty(): void
    {
        $client = $this->client([self::ok(['total_emails' => 2, 'deliverability_buckets' => ['unknown' => 0]])]);
        $result = $client->verifyBatch(['a@b.co', 'c@d.co'], null, true, true);

        $this->assertSame('verify/bulk', substr((string) $this->request()->getUri(), strlen(self::BASE)));
        $this->assertSame(['emails' => ['a@b.co', 'c@d.co'], 'force_refresh' => true, 'include_domain_reputation' => true], $this->json());
        $this->assertSame(0, $result['data']['deliverability_buckets']['unknown']);

        $this->expectException(ValidationException::class);
        $this->client([])->verifyBatch(array_fill(0, 51, 'a@b.co'));
    }

    public function testBaseUrlGetsV1WhenMissing(): void
    {
        $client = new Client('k', 'https://api.billionverify.com/');
        $property = (new ReflectionClass($client))->getProperty('baseUrl');
        $this->assertSame('https://api.billionverify.com/v1/', $property->getValue($client));

        $client = new Client('k', 'https://api.billionverify.com/v1');
        $this->assertSame('https://api.billionverify.com/v1/', $property->getValue($client));
    }

    public function testBlankApiKeyIsRefused(): void
    {
        $this->expectException(AuthenticationException::class);
        new Client('  ');
    }

    // ------------------------------------------------------------ disposable

    public function testCheckDisposablePostAndQuery(): void
    {
        $client = $this->client([
            self::ok(['is_disposable' => true]),
            self::ok(['is_disposable' => true]),
        ]);
        $this->assertTrue($client->checkDisposable('x@mailinator.com')['data']['is_disposable']);
        $this->assertTrue($client->checkDisposableViaQuery('x+t@mailinator.com')['data']['is_disposable']);

        $this->assertSame('POST', $this->request(0)->getMethod());
        $this->assertSame(self::BASE . 'verify/disposable', (string) $this->request(0)->getUri());
        $this->assertSame(['email' => 'x@mailinator.com'], $this->json(0));
        $this->assertSame('GET', $this->request(1)->getMethod());
        $this->assertSame('email=x%2Bt%40mailinator.com', $this->request(1)->getUri()->getQuery());
    }

    // ----------------------------------------------------------------- files

    public function testUploadFileSendsMultipartWithItsOwnContentType(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bv') . '.csv';
        file_put_contents($path, "email\na@b.co\n");
        $client = $this->client([self::ok(['task_id' => 'job-1'])]);

        $result = $client->uploadFile($path, false, 'email', true);
        unlink($path);

        $req = $this->request();
        $this->assertSame('job-1', $result['data']['task_id']);
        $this->assertSame(self::BASE . 'verify/file', (string) $req->getUri());
        $this->assertSame('test-key', $req->getHeaderLine('BV-API-KEY'));
        $this->assertStringStartsWith('multipart/form-data; boundary=', $req->getHeaderLine('Content-Type'));
        $body = (string) $req->getBody();
        $this->assertStringContainsString('name="check_smtp"', $body);
        $this->assertMatchesRegularExpression('/name="check_smtp"\r\nContent-Length: 5\r\n\r\nfalse/', $body);
        $this->assertStringContainsString('name="email_column"', $body);
        $this->assertStringContainsString("email\na@b.co\n", $body);
        $this->assertStringContainsString('name="preserve_original"', $body);
    }

    public function testUploadFileOmitsCheckSmtpByDefaultAndMissingFileIsRefused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bv');
        file_put_contents($path, 'a@b.co');
        $client = $this->client([self::ok(['task_id' => 'j'])]);
        $client->uploadFile($path);
        unlink($path);
        $this->assertStringNotContainsString('name="check_smtp"', (string) $this->request()->getBody());

        $this->expectException(ValidationException::class);
        $client->uploadFile('/nonexistent/file.csv');
    }

    public function testFileJobStatusAndLongPolling(): void
    {
        $client = $this->client([self::ok(['task_id' => 'job-1', 'status' => 'running']), self::ok(['status' => 'completed'])]);
        $this->assertSame('running', $client->getFileJobStatus('job-1')['data']['status']);
        $client->getFileJobStatus('job-1', 600);

        $this->assertSame(self::BASE . 'verify/file/job-1', (string) $this->request(0)->getUri());
        $this->assertSame('timeout=90', $this->request(1)->getUri()->getQuery());
    }

    public function testListFileJobs(): void
    {
        $client = $this->client([
            self::ok(['items' => [['task_id' => 'job-1', 'status' => 'completed', 'file_name' => 'emails.csv']], 'has_more' => true, 'next_cursor' => 'c2']),
            self::ok(['items' => [], 'has_more' => false]),
        ]);
        $page = $client->listFileJobs(5, 'completed', 'c1');
        $this->assertSame('emails.csv', $page['data']['items'][0]['file_name']);
        $this->assertSame('c2', $page['data']['next_cursor']);
        $this->assertSame(self::BASE . 'verify/file?limit=5&status=completed&cursor=c1', (string) $this->request(0)->getUri());

        $client->listFileJobs();
        $this->assertSame('', $this->request(1)->getUri()->getQuery());
    }

    public function testPathIdsAreEscaped(): void
    {
        $client = $this->client([self::ok(['status' => 'running'])]);
        $client->getFileJobStatus('a/b c');
        $this->assertSame(self::BASE . 'verify/file/a%2Fb%20c', (string) $this->request()->getUri());
    }

    public function testWaitForFileJobCompletionStopsOnEveryEndState(): void
    {
        foreach (['completed', 'completed_with_warning', 'failed', 'cancelled', 'paused'] as $end) {
            $client = $this->client([self::ok(['status' => 'running']), self::ok(['status' => 'merging']), self::ok(['status' => $end])]);
            $result = $client->waitForFileJobCompletion('job-1', 7);
            $this->assertSame($end, $result['data']['status']);
            $this->assertSame([7, 7], $this->sleeps);
        }
    }

    public function testWaitForFileJobCompletionTimesOut(): void
    {
        $client = $this->client([self::ok(['status' => 'running'])]);
        $this->expectException(TimeoutException::class);
        $client->waitForFileJobCompletion('job-1', 1, 0);
    }

    public function testResumeJob(): void
    {
        $client = $this->client([self::ok(['task_id' => 'job-1', 'status' => 'processing'])]);
        $this->assertSame('processing', $client->resumeJob('job-1')['data']['status']);
        $this->assertSame('POST', $this->request()->getMethod());
        $this->assertSame(self::BASE . 'jobs/job-1/resume', (string) $this->request()->getUri());
    }

    // ------------------------------------------------------------- downloads

    public function testResultsFiltersAreSentAndFalseOnesAreNot(): void
    {
        $client = $this->client([new Response(200, [], "email\n")]);
        $client->getFileJobResults('job-1', true, false, null, null, null, null, true);
        $this->assertSame('valid=true&risky=true', $this->request()->getUri()->getQuery());
    }

    public function testResultsRedirectToAnotherHostDoesNotCarryTheApiKey(): void
    {
        $client = $this->client([
            new Response(307, ['Location' => 'https://storage.example.net/r/job-1.csv?sig=abc']),
            new Response(200, [], 'csv-data'),
        ]);

        $this->assertSame('csv-data', $client->getFileJobResults('job-1'));
        $this->assertSame('test-key', $this->request(0)->getHeaderLine('BV-API-KEY'));
        $this->assertSame('https://storage.example.net/r/job-1.csv?sig=abc', (string) $this->request(1)->getUri());
        $this->assertFalse($this->request(1)->hasHeader('BV-API-KEY'));
        $this->assertFalse($this->request(1)->hasHeader('EV-API-KEY'));
        $this->assertFalse($this->request(1)->hasHeader('Authorization'));
    }

    public function testResultsRedirectOnTheSameHostKeepsTheApiKey(): void
    {
        $client = $this->client([
            new Response(307, ['Location' => '/v1/files/x']),
            new Response(200, [], 'ok'),
        ]);
        $this->assertSame('ok', $client->getFileJobResults('job-1'));
        $this->assertSame('https://api.billionverify.com/v1/files/x', (string) $this->request(1)->getUri());
        $this->assertSame('test-key', $this->request(1)->getHeaderLine('BV-API-KEY'));
    }

    public function testRedirectLoopGivesUp(): void
    {
        $client = $this->client(array_fill(0, 10, new Response(307, ['Location' => '/v1/verify/file/job-1/results'])));
        try {
            $client->getFileJobResults('job-1');
            $this->fail('expected an exception');
        } catch (BillionVerifyException $e) {
            $this->assertSame('TOO_MANY_REDIRECTS', $e->getErrorCode());
        }
    }

    public function testNetworkErrorMessagesDoNotCarryUrlQueries(): void
    {
        $failure = new ConnectException(
            'cURL error 6: Could not resolve host: storage.example.net (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://storage.example.net/r.csv?sig=SECRETSIG',
            new Request('GET', 'https://storage.example.net/r.csv?sig=SECRETSIG')
        );
        $client = $this->client([$failure]);
        try {
            $client->getCredits();
            $this->fail('expected an exception');
        } catch (BillionVerifyException $e) {
            $this->assertSame('NETWORK_ERROR', $e->getErrorCode());
            $this->assertStringNotContainsString('SECRETSIG', $e->getMessage());
            $this->assertStringContainsString('storage.example.net/r.csv', $e->getMessage());
        }
    }

    public function testATimeoutIsATimeoutException(): void
    {
        $client = $this->client([new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request('GET', 'https://x'))]);
        $this->expectException(TimeoutException::class);
        $client->getCredits();
    }

    // --------------------------------------------------------------- webhooks

    public function testWebhooks(): void
    {
        $client = $this->client([
            self::ok(['id' => 'w1', 'secret' => 's3cret']),
            self::ok(['webhooks' => [['id' => 'w1', 'last_delivery_status' => 'success']], 'total' => 1]),
            self::ok(['webhook_id' => 'w1']),
        ]);
        $this->assertSame('s3cret', $client->createWebhook('https://x.test/h', ['file.completed'])['data']['secret']);
        $this->assertSame(['url' => 'https://x.test/h', 'events' => ['file.completed']], $this->json(0));
        $this->assertSame('success', $client->listWebhooks()['data']['webhooks'][0]['last_delivery_status']);
        $client->deleteWebhook('w1');
        $this->assertSame('DELETE', $this->request(2)->getMethod());
        $this->assertSame(self::BASE . 'webhooks/w1', (string) $this->request(2)->getUri());
    }

    private static function sign(string $body, string $timestamp, string $secret): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public function testWebhookDeliverySignature(): void
    {
        $body = '{"event":"file.completed","data":{"job_id":"j1"}}';
        $secret = 'whsec';
        $ts = '1700000000';
        $now = 1700000000;
        $sig = self::sign($body, $ts, $secret);

        $this->assertTrue(Client::verifyWebhookDelivery($body, $sig, $ts, $secret, 300, $now));
        $this->assertTrue(Client::verifyWebhookDelivery($body, substr($sig, 7), $ts, $secret, 300, $now));
        $this->assertFalse(Client::verifyWebhookDelivery($body . ' ', $sig, $ts, $secret, 300, $now));
        $this->assertFalse(Client::verifyWebhookDelivery($body, $sig, $ts, 'other', 300, $now));
        $this->assertFalse(Client::verifyWebhookDelivery($body, $sig, '1700000001', $secret, 300, $now));
        // a signature over the body alone (the old scheme) does not pass
        $this->assertFalse(Client::verifyWebhookDelivery($body, 'sha256=' . hash_hmac('sha256', $body, $secret), $ts, $secret, 300, $now));
    }

    public function testWebhookDeliveryTimeWindow(): void
    {
        $body = '{}';
        $sig = self::sign($body, '1700000000', 's');
        $this->assertFalse(Client::verifyWebhookDelivery($body, $sig, '1700000000', 's', 300, 1700000301));
        $this->assertFalse(Client::verifyWebhookDelivery($body, $sig, '1700000000', 's', 300, 1699999699));
        $this->assertTrue(Client::verifyWebhookDelivery($body, $sig, '1700000000', 's', 300, 1700000300));
        $this->assertTrue(Client::verifyWebhookDelivery($body, $sig, '1700000000', 's', 0, 1800000000));
    }

    public function testWebhookDeliveryRejectsBadInput(): void
    {
        $body = '{}';
        foreach (['', '  '] as $secret) {
            $this->assertFalse(Client::verifyWebhookDelivery($body, self::sign($body, '1700000000', $secret), '1700000000', $secret, 300, 1700000000));
        }
        foreach (['-1', '-9223372036854775808', '9223372036854775807', '99999999999999999999', '1e9', '12.5', '0x10', ' 1700000000', ''] as $ts) {
            $this->assertFalse(Client::verifyWebhookDelivery($body, self::sign($body, $ts, 's'), $ts, 's', 0, 1700000000), "timestamp {$ts}");
        }
        $this->assertFalse(Client::verifyWebhookDelivery($body, 'sha256=', '1700000000', 's', 300, 1700000000));
    }

    public function testOldBodyOnlySignatureStillWorksButRefusesEmptySecret(): void
    {
        $this->assertTrue(Client::verifyWebhookSignature('x', 'sha256=' . hash_hmac('sha256', 'x', 's'), 's'));
        $this->assertFalse(Client::verifyWebhookSignature('x', 'sha256=' . hash_hmac('sha256', 'x', ' '), ' '));
    }

    // ---------------------------------------------------------- domain search

    public function testCreateDomainSearch(): void
    {
        $client = $this->client([self::ok(['search_id' => 's1', 'status' => 'queued'], 202)]);
        $result = $client->createDomainSearch('example.com', 10, false, 50);

        $this->assertSame('s1', $result['data']['search_id']);
        $this->assertSame(self::BASE . 'domain/search', (string) $this->request()->getUri());
        $this->assertSame(['domain' => 'example.com', 'max_emails' => 10, 'include_role_based' => false, 'max_pages' => 50], $this->json());
    }

    public function testCreateDomainSearchValidatesMaxEmails(): void
    {
        $client = $this->client([]);
        foreach ([0, 201, -5] as $bad) {
            try {
                $client->createDomainSearch('example.com', $bad);
                $this->fail("{$bad} accepted");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertCount(0, $this->history);
    }

    public function testWaitForDomainSearch(): void
    {
        $client = $this->client([
            self::ok(['status' => 'queued']),
            self::ok(['status' => 'completed', 'result' => ['emails' => [['email' => 'a@example.com']]]]),
        ]);
        $done = $client->waitForDomainSearch('s1');
        $this->assertSame('a@example.com', $done['data']['result']['emails'][0]['email']);
        $this->assertSame([5], $this->sleeps);
        $this->assertSame(self::BASE . 'domain/search/s1', (string) $this->request(0)->getUri());
    }

    public function testWaitForDomainSearchTimesOut(): void
    {
        $client = $this->client([self::ok(['status' => 'running'])]);
        $this->expectException(TimeoutException::class);
        $client->waitForDomainSearch('s1', 1, 0);
    }

    public function testDomainSearchBatchLifecycle(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bv') . '.csv';
        file_put_contents($path, "domain\nexample.com\n");
        $client = $this->client([
            self::ok(['batch_id' => 'b1', 'status' => 'queued'], 202),
            self::ok(['items' => [['batch_id' => 'b1']], 'has_more' => true, 'next_cursor' => 'c2']),
            self::ok(['batch_id' => 'b1', 'progress' => ['processed' => 3]]),
            new Response(200, ['Content-Type' => 'text/csv'], "row_no,domain\n1,example.com\n"),
        ]);

        $created = $client->createDomainSearchBatch($path, 5, false, 20, ['domain' => 'Company Website']);
        unlink($path);
        $this->assertSame('b1', $created['data']['batch_id']);
        $body = (string) $this->request(0)->getBody();
        $this->assertSame(self::BASE . 'domain/search/batch', (string) $this->request(0)->getUri());
        $this->assertMatchesRegularExpression('/name="max_emails"\r\nContent-Length: 1\r\n\r\n5/', $body);
        $this->assertStringContainsString('name="include_role_based"', $body);
        $this->assertStringContainsString('name="max_pages"', $body);
        $this->assertStringContainsString('{"domain":"Company Website"}', $body);
        $this->assertStringContainsString("domain\nexample.com\n", $body);

        $page = $client->listDomainSearchBatches(5, 'completed', 'c1');
        $this->assertTrue($page['data']['has_more']);
        $this->assertSame('limit=5&status=completed&cursor=c1', $this->request(1)->getUri()->getQuery());

        $this->assertSame(3, $client->getDomainSearchBatch('b1')['data']['progress']['processed']);
        $this->assertSame("row_no,domain\n1,example.com\n", $client->downloadDomainSearchBatchResults('b1'));
        $this->assertSame(self::BASE . 'domain/search/batch/b1/results', (string) $this->request(3)->getUri());
    }

    public function testListDomainSearchBatchesWithoutArguments(): void
    {
        $client = $this->client([self::ok(['items' => []])]);
        $client->listDomainSearchBatches();
        $this->assertSame('', $this->request()->getUri()->getQuery());
    }

    public function testBatchResultsNotReadyIs409(): void
    {
        $client = $this->client([self::failure(409, 'NOT_READY', 'Results are not ready yet')]);
        try {
            $client->downloadDomainSearchBatchResults('b1');
            $this->fail('expected an exception');
        } catch (BillionVerifyException $e) {
            $this->assertSame(409, $e->getStatusCode());
            $this->assertSame('NOT_READY', $e->getErrorCode());
        }
    }

    public function testBatchResultsDownloadDoesNotLeakTheKeyEither(): void
    {
        $client = $this->client([
            new Response(307, ['Location' => 'https://storage.example.net/b1.csv?sig=zz']),
            new Response(200, [], 'csv'),
        ]);
        $this->assertSame('csv', $client->downloadDomainSearchBatchResults('b1'));
        $this->assertFalse($this->request(1)->hasHeader('BV-API-KEY'));
    }

    // ----------------------------------------------------------------- errors

    public function testErrorsAreRetriedUsingRetryAfter(): void
    {
        $client = $this->client([
            self::failure(429, 'RATE_LIMIT_EXCEEDED', 'slow down', ['Retry-After' => '7']),
            self::ok(['credits_balance' => 1]),
        ]);
        $this->assertSame(1, $client->getCredits()['data']['credits_balance']);
        $this->assertSame([7], $this->sleeps);
    }

    public function testServerErrorsBackOffExponentially(): void
    {
        $client = $this->client([self::failure(503, 'X', 'down'), self::failure(502, 'X', 'down'), self::ok(['credits_balance' => 2])]);
        $client->getCredits();
        $this->assertSame([2, 4], $this->sleeps);
    }

    public function testGivesUpAfterTheConfiguredAttempts(): void
    {
        $client = $this->client(array_fill(0, 3, self::failure(429, 'RATE_LIMIT_EXCEEDED', 'slow', ['Retry-After' => '3'])));
        try {
            $client->getCredits();
            $this->fail('expected an exception');
        } catch (RateLimitException $e) {
            $this->assertSame(3, $e->getRetryAfter());
            $this->assertCount(3, $this->history);
            $this->assertSame([3, 3], $this->sleeps);
        }
    }

    public function testClientErrorsAreNotRetried(): void
    {
        $client = $this->client([self::failure(404, 'JOB_NOT_FOUND', 'The specified job was not found')]);
        try {
            $client->getFileJobStatus('nope');
            $this->fail('expected an exception');
        } catch (NotFoundException $e) {
            $this->assertSame('The specified job was not found', $e->getMessage());
            $this->assertCount(1, $this->history);
        }
    }

    public function testErrorWithoutAJsonBody(): void
    {
        $client = $this->client([new Response(418, [], 'teapot')]);
        try {
            $client->getCredits();
            $this->fail('expected an exception');
        } catch (BillionVerifyException $e) {
            $this->assertSame(418, $e->getStatusCode());
            $this->assertSame('UNKNOWN_ERROR', $e->getErrorCode());
        }
    }

    public function testAnInvalidSuccessBodyIsAnInvalidResponse(): void
    {
        $client = $this->client([new Response(200, [], '<html>')]);
        try {
            $client->getCredits();
            $this->fail('expected an exception');
        } catch (BillionVerifyException $e) {
            $this->assertSame('INVALID_RESPONSE', $e->getErrorCode());
        }
    }
}
