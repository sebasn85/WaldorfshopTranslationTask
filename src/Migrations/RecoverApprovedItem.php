<?php
namespace WaldorfshopTranslationTask\Migrations;
use Plenty\Plugin\Log\Loggable;
use Plenty\Modules\Plugin\DataBase\Contracts\DataBase;
use WaldorfshopTranslations\Models\StateEntry;
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Core\TranslationIssue;
use WaldorfshopTranslations\Repositories\StateRepository;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\HttpClient;

/** Continue only the approved, unwritten single-item attempt. */
class RecoverApprovedItem
{
    use Loggable;
    public function run(StateRepository $store, Gateway $gateway, HttpClient $http, DataBase $db)
    {
        $report = ['item_id'=>42989741, 'at'=>gmdate('c'), 'result'=>null];
        $marker = 'manual:42989741:2026-12-18'; $locked = false; $stage = 'configuration';
        try {
            if ($http->option('automaticEnabled', '0') !== '0' || $http->option('writesAllowed', '0') !== '1' || (int)$http->option('pilotItemId', '0') !== 42989741) {
                throw new TranslationIssue('configuration', 'Requires automation off, saving on and approved pilot.');
            }
            $stage = 'stale_lock_review';
            $oldLock = $store->get('global-lock');
            if ($oldLock !== null) {
                $attemptBefore = $store->get($marker); $jobBefore = $store->get('job:42989741');
                $started = strtotime($oldLock['started'] ?? '');
                $approvedAt = strtotime($attemptBefore['at'] ?? '');
                $expectedHash = '3868b3e52063d564d82b6047a34af883637ef617cc6ae66b3fe989328ad40262';
                if (!$started || !$approvedAt || $approvedAt < $started || $approvedAt - $started > 120 || time() - $started < 600 ||
                    ($attemptBefore['status'] ?? '') !== 'started' || ($attemptBefore['source_hash'] ?? '') !== $expectedHash ||
                    ($jobBefore['source_hash'] ?? '') !== $expectedHash || !empty($jobBefore['write_started']) || !empty($jobBefore['tagging_started'])) {
                    throw new TranslationIssue('lock_review', 'Only an expired lock belonging to this approved unwritten attempt may be recovered.');
                }
                $latestActivity = $started;
                foreach (($jobBefore['requests'] ?? []) as $fields) { foreach ($fields as $key) {
                    $request = $store->get($key);
                    if (!is_array($request) || ($request['state'] ?? '') !== 'responded') { throw new TranslationIssue('request_review', 'Every issued request must have a retained response before lock recovery.'); }
                    $latestActivity = max($latestActivity, strtotime($request['reserved_at'] ?? '') ?: 0);
                    $cache = $store->get('cache:' . substr($key, 8));
                    if (!is_array($cache) || !is_string($cache['text'] ?? null)) { throw new TranslationIssue('request_review', 'Paid response cache missing.'); }
                    $latestActivity = max($latestActivity, strtotime($cache['translated_at'] ?? '') ?: 0);
                } }
                $report['stale_lock'] = ['started'=>$oldLock['started'], 'latest_activity'=>gmdate('c', $latestActivity), 'minimum_idle_seconds'=>600];
                if (time() - $latestActivity < 600) { throw new TranslationIssue('lock_recent', 'Recent activity: do not recover this lock yet.'); }
                $lockRows = $db->query(StateEntry::class)->where('stateKey', '=', 'global-lock')->get();
                if (count($lockRows) !== 1) { throw new TranslationIssue('lock_review', 'Lock identity changed.'); }
                $lockRow = $lockRows[0];
                if (is_array($lockRow)) { $lockRow = $db->find(StateEntry::class, $lockRow['id']); }
                if ($lockRow->payload !== $oldLock || $store->get('job:42989741') !== $jobBefore) { throw new TranslationIssue('lock_review', 'State changed during lock review.'); }
                $db->delete($lockRow); $report['stale_lock']['removed'] = true;
            }
            $stage = 'lock'; $store->acquire(); $locked = true;
            $attempt = $store->get($marker);
            if (is_array($attempt) && ($attempt['status'] ?? '') === 'complete') { $report['result'] = $attempt; }
            else {
                $http->setDeadline(time() + 300); $stage = 'preflight';
                $settings = $gateway->preflight($http->settings());
                if ($settings['plenty_origin'] !== 'https://p43817.my.plentysystems.com' || $settings['operator_user_id'] !== 197 || $settings['ready_tag_id'] !== 141 || $settings['review_tag_id'] !== 354 || $settings['targets'] !== TranslationEngine::TARGETS) {
                    throw new TranslationIssue('configuration', 'Unexpected account or policy.');
                }
                $stage = 'candidate'; $selected = null;
                foreach ($gateway->candidates() as $candidate) { if ($candidate['item_id'] === 42989741) { $selected = $candidate; break; } }
                if ($selected === null || !in_array(38816, $selected['tagged_variation_ids'], true)) { throw new TranslationIssue('trigger_missing', 'Approved trigger missing.'); }
                $stage = 'plan';
                $engine = pluginApp(TranslationEngine::class, [$store, $gateway, $settings, function () use ($http) { $http->checkDeadline(); }]);
                $fresh = $engine->plan($selected); $job = $store->get('job:42989741'); $archive = $store->get('archive:42989741:2026-12-18');
                if (!is_array($attempt) || ($attempt['status'] ?? '') !== 'started' || !is_array($job) || !is_array($archive) || !empty($job['write_started']) || !empty($job['tagging_started']) || !empty($archive['write_started']) || ($archive['status'] ?? '') !== 'blocked' || $job['source_hash'] !== $fresh['source_hash'] || $attempt['source_hash'] !== $fresh['source_hash'] || $fresh['conflicts']) {
                    throw new TranslationIssue('review_required', 'Approved unwritten attempt, unchanged source and conflict-free plan required.');
                }
                $stage = 'engine_run'; $report['result'] = $engine->run($selected, true);
                $stage = 'marker_complete'; $store->put($marker, $report['result'] + ['at'=>gmdate('c'), 'source_hash'=>$fresh['source_hash']]);
            }
        } catch (\Throwable $error) {
            $report['issue'] = TranslationIssue::details($error);
            $report['error_site'] = ['stage'=>$stage, 'file'=>basename($error->getFile()), 'line'=>$error->getLine(), 'message_hash'=>hash('sha256', $error->getMessage())];
            $report['trace'] = [];
            foreach (array_slice($error->getTrace(), 0, 10) as $frame) { $report['trace'][] = ['file'=>basename($frame['file'] ?? ''), 'line'=>$frame['line'] ?? null, 'class'=>$frame['class'] ?? '', 'function'=>$frame['function'] ?? '']; }
        } finally { $http->setDeadline(0); if ($locked) { $store->release(); } }
        try {
            $job = $store->get('job:42989741');
            $report['job'] = is_array($job) ? array_intersect_key($job, array_flip(['status','write_started','phase','failure','validation_error','conflicts','source_hash','active_language','active_field','requests'])) : null;
            $report['request_states'] = [];
            foreach (($job['requests'] ?? []) as $lang=>$fields) { foreach ($fields as $field=>$key) { $request = $store->get($key); $report['request_states'][$lang][$field] = is_array($request) ? array_intersect_key($request, array_flip(['state','attempts','failure','billed_characters'])) : null; } }
        } catch (\Throwable $error) { $report['inspection_issue'] = TranslationIssue::details($error); }
        $this->getLogger('RecoveredItem42989741')->error('Approved single-item continuation result', ['report_json'=>json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
}
