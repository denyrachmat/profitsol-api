<?php

namespace App\Jobs\CMS;

use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionItem;
use App\Services\CMS\FormSubmissionItemClaimer;
use App\Services\CMS\FormSubmissionItemProcessor;
use App\Services\CMS\FormSubmissionArtifactDispatcher;
use App\Services\CMS\FormSubmissionDownloadService;
use App\Services\CMS\FormSubmissionItemState;
use App\Services\CMS\FormSubmissionProgressService;
use App\Support\CMS\SubmitConfigParser;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

/**
 * Dormant CMS queue worker; it is not dispatched from storeAnswers yet.
 *
 * Later dispatch integration contract: a persistence failure other than a
 * duplicate-key (SQLSTATE 23000) race must NOT be reported as a successful or
 * queued submission. The caller must surface a controlled failure and log it,
 * or explicitly mark the submission as not queued. A duplicate-key failure may
 * be retried once after re-reading by submission_identity_key /
 * idempotency_key. This job only processes an already-persisted item.
 */
final class ProcessFormSubmissionItem implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 120, 300];

    public int $timeout = 660;

    public bool $failOnTimeout = true;

    public function __construct(public int $submissionItemId, public bool $allowRetry = true)
    {
        $this->onQueue('cms_submissions');
    }

    public function handle(): void
    {
        $item = (new FormSubmissionItemClaimer())->claim($this->submissionItemId);
        if ($item === null) {
            return;
        }

        $parent = FormSubmission::find($item->submission_id);
        if ($parent === null) {
            $this->finish($item, 'failed', null, 'parent_not_found', null);
            return;
        }

        $this->publishProgress($item->submission_id);

        $context = $this->context($parent, $item);
        if (($context['status'] ?? '') !== 'ready') {
            $error = (string) ($context['error'] ?? 'context_failed');

            // A missing action is often transient (form setup being saved, or a
            // shared queue worker reading a stale/empty setup). Retry a few
            // times before giving up so a valid submission isn't lost.
            if ($error === 'action_not_found' && $this->retry($item, $error)) {
                throw new \RuntimeException('action_not_found');
            }

            $this->finish($item, 'failed', null, $error, null);
            return;
        }

        $request = $context['request'];

        try {
            $result = $this->send($request, (string) $parent->username);
            $status = (int) ($result['status_code'] ?? 0);
        } catch (ConnectException $e) {
            if ($this->retry($item, 'connect_error')) {
                throw $e;
            }
            return;
        } catch (RequestException $e) {
            $response = $e->getResponse();
            $code = $response === null ? null : $response->getStatusCode();
            if ($code === null) {
                if ($this->retry($item, 'request_error')) {
                    throw $e;
                }
                return;
            }
            if ($this->retryable($code)) {
                if ($this->retry($item, 'HTTP ' . $code)) {
                    throw $e;
                }
                return;
            }
            $this->finish($item, 'failed', null, 'HTTP ' . $code, null);
            return;
        } catch (\InvalidArgumentException $e) {
            $this->finish($item, 'failed', null, 'invalid_request', null);
            return;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->finish($item, 'failed', null, 'HTTP ' . $e->getStatusCode(), null);
            return;
        } catch (\Throwable $e) {
            if ($this->retry($item, 'unexpected_error')) {
                throw $e;
            }
            return;
        }

        if (!empty($result['invalid_download'])) {
            $this->finish($item, 'failed', null, (string) ($result['download_error'] ?? 'invalid_download'), null);
            return;
        }

        $failure = $this->failureMessage($status, $result);

        if ($this->retryable($status)) {
            if ($this->retry($item, $failure)) {
                throw new \RuntimeException('Retryable CMS API failure ' . $failure);
            }
            return;
        }

        if ($status >= 200 && $status < 300) {
            $this->finish(
                $item,
                'success',
                null,
                null,
                json_encode($result),
                $result['ticket_number'] ?? null
            );

            if (($result['is_download'] ?? false) === true) {
                try {
                    app(FormSubmissionArtifactDispatcher::class)->maybeDispatch(
                        (int) $item->submission_id,
                        (string) $item->action_key
                    );
                } catch (\Throwable $e) {
                    logger()->warning('CMS combine dispatch failed: ' . $e->getMessage());
                }
            }

            return;
        }

        $this->finish($item, 'failed', null, $failure, null);
    }

    public function failed(\Throwable $e): void
    {
        $item = FormSubmissionItem::find($this->submissionItemId);
        if ($item === null || $item->status === 'success') {
            return;
        }

        $this->finish($item, 'failed', null, get_class($e), null);
    }

    private function context(FormSubmission $parent, FormSubmissionItem $item): array
    {
        $setup = app(\App\Http\Controllers\API\CMS\FormController::class)->getSetupFormsForForm((string) $parent->cfm_id);
        $parsed = (new SubmitConfigParser())->parse($setup);
        $action = null;

        foreach ($parsed['actions'] as $candidate) {
            if ($candidate['action_key'] === $item->action_key) {
                $action = $candidate;
                break;
            }
        }

        if ($action === null) {
            return ['status' => 'failed', 'error' => 'action_not_found'];
        }

        $answers = [];
        $rows = DB::connection('sqlsrv_cms')
            ->table('cms_form_ans_user_det')
            ->where('cfm_id', $parent->cfm_id)
            ->where('cfaud_batch', $parent->cfaud_batch)
            ->get();

        foreach ($rows as $row) {
            $value = $row->cfm_val;
            $decoded = json_decode((string) $value, true);
            $answers[(string) $row->cfmd_id] = (json_last_error() === JSON_ERROR_NONE && (is_array($decoded) || is_object($decoded)))
                ? $decoded
                : $value;
        }

        $result = (new FormSubmissionItemProcessor())->process($action, $item->toArray(), ['answers' => $answers]);

        if (($result['status'] ?? '') !== 'planned') {
            return ['status' => 'failed', 'error' => (string) ($result['error'] ?? 'processor_failed')];
        }

        $request = $result['request'];

        if (($request['type'] ?? 'api') === 'ticketing') {
            $priorItem = FormSubmissionItem::query()
                ->where('submission_id', $parent->id)
                ->where('action_key', $item->action_key)
                ->where('item_index', $item->item_index)
                ->where('id', '!=', $item->id)
                ->whereNotNull('item_reference')
                ->orderByDesc('id')
                ->first();

            if ($priorItem !== null) {
                $linkedTicket = \App\Models\TICKETING\Ticket::query()
                    ->where('tktt_number', $priorItem->item_reference)
                    ->first();

                if ($linkedTicket !== null) {
                    $request['existing_ticket_id'] = (int) $linkedTicket->id;
                }
            }
        }

        return ['status' => 'ready', 'request' => $request];
    }

    private function send(array $request, ?string $username = null): array
    {
        if (($request['type'] ?? 'api') === 'ticketing') {
            $ticketService = app(\App\Services\TICKETING\TicketService::class);
            $existingTicketId = (int) ($request['existing_ticket_id'] ?? 0);

            if ($existingTicketId > 0) {
                $existing = \App\Models\TICKETING\Ticket::find($existingTicketId);

                if ($existing !== null) {
                    $ticket = $ticketService->updateFromCms(
                        $existing,
                        (string) $username,
                        (array) ($request['payload'] ?? [])
                    );

                    return [
                        'status_code' => 200,
                        'ticket_id' => (int) $ticket->id,
                        'ticket_number' => $ticket->tktt_number,
                        'updated' => true,
                    ];
                }
            }

            $ticket = $ticketService->create(
                (string) $username,
                (array) ($request['payload'] ?? [])
            );

            return [
                'status_code' => 200,
                'ticket_id' => (int) $ticket->id,
                'ticket_number' => $ticket->tktt_number,
                'updated' => false,
            ];
        }

        $method = strtoupper((string) ($request['method'] ?? 'POST'));
        $url = (string) ($request['apiUrl'] ?? '');
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $headers = is_array($request['headers'] ?? null) ? $request['headers'] : [];
        $isDownload = (bool) ($request['isDownload'] ?? false);

        if ($url === '') {
            throw new \InvalidArgumentException('missing api url');
        }

        if (!empty($request['supports_idempotency']) && !empty($request['idempotency_key'])) {
            $headers['Idempotency-Key'] = (string) $request['idempotency_key'];
        }

        $headers['Accept'] = $headers['Accept'] ?? 'application/json';

        if ($username !== null && $username !== '' && !isset($headers['username'])) {
            $headers['username'] = $username;
        }

        $options = [
            'headers' => $headers,
            'timeout' => 620,
            'connect_timeout' => 30,
            'http_errors' => false,
            'allow_redirects' => !$isDownload,
        ];

        $download = null;
        $downloadService = null;

        if ($isDownload) {
            $downloadService = new FormSubmissionDownloadService();
            $download = $downloadService->prepare($this->submissionItemId);
            $options['sink'] = $download['path'];
        }

        if ($method === 'GET') {
            $options['query'] = $params;
        } elseif ($isDownload) {
            $options['json'] = $params;
        } else {
            $options['form_params'] = $params;
        }

        try {
            $response = (new Client())->request($method, $url, $options);
        } catch (\Throwable $e) {
            if ($downloadService !== null && $download !== null) {
                $downloadService->discard($download);
            }

            throw $e;
        }

        $status = $response->getStatusCode();

        if (!$isDownload) {
            return [
                'status_code' => $status,
                'error_detail' => $this->responseErrorDetail((string) $response->getBody()),
            ];
        }

        if ($status < 200 || $status >= 300) {
            $detail = null;
            if (is_file((string) ($download['path'] ?? ''))) {
                $detail = $this->responseErrorDetail((string) @file_get_contents($download['path']));
            }

            $downloadService->discard($download);

            return ['status_code' => $status, 'error_detail' => $detail];
        }

        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        if (strpos($contentType, 'text/html') !== false) {
            $downloadService->discard($download);

            return [
                'status_code' => $status,
                'is_download' => true,
                'invalid_download' => true,
                'download_error' => 'html_response',
            ];
        }

        return array_merge(
            ['status_code' => $status, 'is_download' => true],
            $downloadService->finalize($download, $response)
        );
    }

    /**
     * Turn an API response body into a short, human readable reason so the
     * submission item stores why it failed instead of only "HTTP 422".
     */
    private function responseErrorDetail(string $body): ?string
    {
        $body = trim($body);
        if ($body === '') {
            return null;
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $parts = [];

            if (isset($decoded['message']) && is_string($decoded['message']) && trim($decoded['message']) !== '') {
                $parts[] = trim($decoded['message']);
            }

            if (isset($decoded['errors']) && is_array($decoded['errors'])) {
                foreach ($decoded['errors'] as $field => $messages) {
                    $messages = is_array($messages) ? implode(' ', array_map('strval', $messages)) : (string) $messages;
                    $parts[] = $field . ': ' . $messages;
                }
            }

            if ($parts !== []) {
                $body = implode(' | ', $parts);
            }
        }

        $body = trim((string) preg_replace('/\s+/', ' ', strip_tags($body)));

        return $body === '' ? null : mb_substr($body, 0, 500);
    }

    private function failureMessage(int $status, array $result): string
    {
        $detail = trim((string) ($result['error_detail'] ?? ''));

        return $detail === '' ? 'HTTP ' . $status : 'HTTP ' . $status . ': ' . $detail;
    }

    private function retry(FormSubmissionItem $item, string $error): bool
    {
        if (!$this->allowRetry) {
            $this->finish($item, 'failed', null, $error, null);
            return false;
        }

        $state = new FormSubmissionItemState();

        if (!$state->shouldRetry((int) $item->attempts, (int) $this->tries, true)) {
            $this->finish($item, 'failed', null, $error, null);
            return false;
        }

        $this->finish($item, 'retrying', $state->backoffForAttempt((int) $item->attempts), $error, null);

        return true;
    }

    private function finish(
        FormSubmissionItem $item,
        string $status,
        ?int $delay,
        ?string $error,
        ?string $result,
        ?string $reference = null
    ): void {
        if ($status === 'failed') {
            logger()->warning('CMS form submission item failed', [
                'submission_item_id' => (int) $item->id,
                'submission_id' => (int) $item->submission_id,
                'action_key' => (string) $item->action_key,
                'error' => $error,
            ]);
        }

        $parent = DB::connection('sqlsrv_cms')->transaction(function () use ($item, $status, $delay, $error, $result, $reference) {
            $attributes = [
                'status' => $status,
                'locked_at' => null,
                'locked_by' => null,
            ];

            if ($status === 'retrying') {
                $attributes['available_at'] = now()->addSeconds($delay ?? 0);
                $attributes['completed_at'] = null;
                $attributes['last_error'] = $this->text($error);
            } elseif ($status === 'success') {
                $attributes['completed_at'] = now();
                $attributes['available_at'] = null;
                $attributes['result'] = $result;
                $attributes['last_error'] = null;

                if ($reference !== null && $reference !== '') {
                    $attributes['item_reference'] = $reference;
                }
            } else {
                $attributes['completed_at'] = now();
                $attributes['available_at'] = null;
                $attributes['last_error'] = $this->text($error);
            }

            $item->update($attributes);

            return (new FormSubmissionProgressService())->recalculate($item->submission_id);
        });

        if (!empty($parent)) {
            app(\App\Services\CMS\FormSubmissionProgressPublisher::class)->publish($parent);
        }
    }

    private function publishProgress(int $parentId): void
    {
        $parent = DB::connection('sqlsrv_cms')->transaction(function () use ($parentId) {
            return (new FormSubmissionProgressService())->recalculate($parentId);
        });

        if (!empty($parent)) {
            app(\App\Services\CMS\FormSubmissionProgressPublisher::class)->publish($parent);
        }
    }

    private function retryable(int $status): bool
    {
        return in_array($status, [408, 425, 429], true) || $status >= 500;
    }

    private function text(?string $value): ?string
    {
        return $value === null ? null : mb_substr($value, 0, 1000);
    }
}
