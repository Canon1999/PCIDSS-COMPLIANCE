<?php

namespace App\Services;

use App\Models\Evidence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class EvidenceLifecycle
{
    private function event(Evidence $evidence, string $event, string $outcome = 'success', ?string $reason = null): void
    {
        app(SecurityAuditLog::class)->console($event, institutionId: $evidence->assessment->institution_id,
            outcome: $outcome, reason: $reason, resourceType: 'evidence', resourceId: $evidence->id);
    }

    private function eligible(Evidence $evidence): bool
    {
        return $evidence->retired_at !== null && $evidence->purged_at === null
            && $evidence->retain_until !== null && $evidence->retain_until->lte(now())
            && ! $evidence->retention_hold && app(EvidenceVault::class)->safePath($evidence->file_path);
    }

    public function execute(int $id, string $action): bool
    {
        $ok = DB::transaction(function () use ($id, $action) {
            $item = Evidence::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($action === 'purge') {
                if (! $this->eligible($item)) {
                    $this->event($item, 'evidence.purge_rejected', 'denied', 'retention_policy');
                    return false;
                }
                if ($item->purge_requested_at === null) {
                    $item->forceFill(['purge_requested_at' => now()])->save();
                    $this->event($item, 'evidence.purge_requested');
                }
                return true;
            }
            if (in_array($action, ['hold', 'release'], true) && $item->purged_at === null) {
                $item->forceFill(['retention_hold' => $action === 'hold'])->save();
                $this->event($item, 'evidence.'.$action);
                return true;
            }
            if ($action !== 'scan' || $item->retired_at !== null || $item->purged_at !== null
                || ! in_array($item->scan_status, ['pending', 'error', 'clean'], true)) {
                $this->event($item, 'evidence.operation_rejected', 'denied', 'invalid_state');
                return false;
            }
            try {
                $bytes = app(EvidenceVault::class)->read($item);
                $status = app(EvidenceScanner::class)->scan($bytes);
                if (! in_array($status, ['clean', 'blocked', 'error'], true)) {
                    $status = 'error';
                }
            } catch (HttpException $exception) {
                $status = $exception->getStatusCode() === 409 ? 'integrity_failed' : 'error';
            } catch (Throwable) {
                $status = 'error';
            }
            $item->forceFill(['scan_status' => $status, 'scanned_at' => now()])->save();
            $this->event($item, 'evidence.scan_'.$status, $status === 'clean' ? 'success' : 'denied');
            return $status === 'clean';
        });

        if (! $ok || $action !== 'purge') {
            return $ok;
        }
        // The intent is committed before filesystem IO; a failed final audit is retryable.
        return DB::transaction(function () use ($id) {
            $item = Evidence::whereKey($id)->lockForUpdate()->firstOrFail();
            if (! $this->eligible($item) || $item->purge_requested_at === null) {
                $this->event($item, 'evidence.purge_rejected', 'denied', 'retention_policy');
                return false;
            }
            try {
                $disk = Storage::disk('local');
                $deleted = ! $disk->exists($item->file_path) || $disk->delete($item->file_path);
            } catch (Throwable) {
                $deleted = false;
            }
            if (! $deleted) {
                $this->event($item, 'evidence.purge_failed', 'failure', 'storage_error');
                return false;
            }
            $item->forceFill(['purged_at' => now()])->save();
            $this->event($item, 'evidence.purged');
            return true;
        });
    }
}
