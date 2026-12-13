# Changelog

## 1.2.1

- The README links the free [BillionVerify Email Checker](https://billionverify.com/email-checker): no sign-up, a live SMTP check on a single address, and unlimited runs of up to 1,000 addresses.

## 1.2.0

- New `listFileJobs(limit, status, cursor)` for `GET /v1/verify/file`: one page of file jobs, newest first; `data` has `items`, `has_more` and `next_cursor`.
- `getFileJobStatus` long-polls for 0-90 seconds (was 0-300); larger values are sent as 90. The server returns as soon as the job is completed, completed_with_warning, failed, cancelled or paused, and the response includes `file_name`.
- `createWebhook` documents the `domain_search.completed` and `domain_search.batch_completed` events.

## 1.1.0

Additions and fixes; every existing method keeps working.

- New operations: `checkDisposable`, `checkDisposableViaQuery`, `resumeJob`, `createDomainSearch`, `getDomainSearch`, `waitForDomainSearch`, `createDomainSearchBatch`, `listDomainSearchBatches`, `getDomainSearchBatch`, `downloadDomainSearchBatchResults`.
- Requests authenticate with the `BV-API-KEY` header (the older `EV-API-KEY` name is no longer sent).
- `verify` and `verifyBatch` accept `forceRefresh` and `includeDomainReputation`; `checkSmtp` is sent only when given (it was always sent as `true`). `uploadFile` likewise.
- `waitForFileJobCompletion` also returns for `completed_with_warning`, `cancelled` and `paused`, and polls at least once.
- New `verifyWebhookDelivery` verifies the HMAC over `"<timestamp>.<body>"` with a time window (default 300 s); an empty secret never verifies. `verifyWebhookSignature` is kept, documented as not matching the server's signing, and now refuses an empty secret.
- Result files are downloaded without sending the API key to the storage host (redirects are followed by the client, 5 hops at most); other-host redirects of any download are treated the same way.
- Network error messages no longer contain URL query strings.
- File uploads are sent with their own `multipart/form-data` content type (the client used to send `application/json` as a default header).
- `getFileJobStatus` long polling extends the request timeout; `listWebhooks` and the other methods raise `INVALID_RESPONSE` for a body that is not JSON.
- `baseUrl` gets `/v1` appended when it is missing.
- Retry waits can be replaced through the new optional `sleeper` constructor argument (used by the tests).

## 1.0.3 and earlier

See the git history.
