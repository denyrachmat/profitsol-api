<?php

namespace App\Jobs\CMS;

use App\Models\CMS\FormSubmission;
use App\Models\CMS\FormSubmissionItem;
use App\Services\CMS\FormSubmissionItemClaimer;
use App\Services\CMS\FormSubmissionItemProcessor;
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

    public int $timeout = 120;

    public bool $failOnTimeout = true;

    public function __construct(public int $submissionItemId)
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
            $this->finish($item, 'failed', null, (string) ($context['error'] ?? 'context_failed'), null);
            return;
        }

        $request = $context['request'];
        if (($request['isDownload'] ?? false) === true) {
            $this->finish($item, 'failed', null, 'download_not_supported_in_v1', null);
            return;
        }

        try {
            $status = $this->send($request);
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
        } catch (\Throwable $e) {
            if ($this->retry($item, 'unexpected_error')) {
                throw $e;
            }
            return;
        }

        if ($this->retryable($status)) {
            if ($this->retry($item, 'HTTP ' . $status)) {
                throw new \RuntimeException('Retryable CMS API failure HTTP ' . $status);
            }
            return;
        }

        if ($status >= 200 && $status < 300) {
            $this->finish($item, 'success', null, null, json_encode(['status_code' => $status]));
            return;
        }

        $this->finish($item, 'failed', null, 'HTTP ' . $status, null);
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

        return ['status' => 'ready', 'request' => $result['request']];
    }

    private function send(array $request): int
    {
        $method = strtoupper((string) ($request['method'] ?? 'POST'));
        $url = (string) ($request['apiUrl'] ?? '');
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];
        $headers = is_array($request['headers'] ?? null) ? $request['headers'] : [];

        if ($url === '') {
            throw new \InvalidArgumentException('missing api url');
        }

        if (!empty($request['supports_idempotency']) && !empty($request['idempotency_key'])) {
            $headers['Idempotency-Key'] = (string) $request['idempotency_key'];
        }

        $options = [
            'headers' => $headers,
            'timeout' => 60,
            'connect_timeout' => 15,
            'http_errors' => false,
        ];

        if ($method === 'GET') {
            $options['query'] = $params;
        } else {
            $options['form_params'] = $params;
        }

        return (new Client())->request($method, $url, $options)->getStatusCode();
    }

    private function retry(FormSubmissionItem $item, string $error): bool
    {
        $state = new FormSubmissionItemState();

        if (!$state->shouldRetry((int) $item->attempts, (int) $this->tries, true)) {
            $this->finish($item, 'failed', null, $error, null);
            return false;
        }

        $this->finish($item, 'retrying', $state->backoffForAttempt((int) $item->attempts), $error, null);

        return true;
    }

    private function finish(FormSubmissionItem $item, string $status, ?int $delay, ?string $error, ?string $result): void
    {
        $parent = DB::connection('sqlsrv_cms')->transaction(function () use ($item, $status, $delay, $error, $result) {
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
