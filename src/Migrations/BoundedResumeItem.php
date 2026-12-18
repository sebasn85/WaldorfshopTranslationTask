<?php
namespace WaldorfshopTranslationTask\Migrations;
use Plenty\Plugin\Log\Loggable;
use Plenty\Modules\Plugin\DataBase\Contracts\DataBase;
use WaldorfshopTranslations\Models\StateEntry;
use WaldorfshopTranslations\Repositories\StateRepository;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\HttpClient;
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Core\TranslationIssue;
use WaldorfshopTranslations\Core\RecoveryReview;
use WaldorfshopTranslations\Core\NightlyBatch;

/** A short, locked continuation of the already paid and reviewed single item. */
class BoundedResumeItem
{
    use Loggable;
    public function run(StateRepository $store, HttpClient $http, DataBase $db)
    {
        $started = time(); $locked = false; $lockStarted = null;
        $expected = '3868b3e52063d564d82b6047a34af883637ef617cc6ae66b3fe989328ad40262';
        $markerKey = 'manual:42989741:2026-12-18';
        $boundedKey = 'manual:42989741:bounded:2026-12-18';
        $report = ['item_id'=>42989741,'at'=>gmdate('c',$started),'maximum_seconds'=>22,'result'=>null];
        try {
            if ($http->option('automaticEnabled','0') !== '0' || $http->option('writesAllowed','0') !== '1' || (int)$http->option('pilotItemId','0') !== 42989741) {
                throw new TranslationIssue('configuration','Approved item, saving on and automation off required.');
            }
            $configured = $http->settings();
            if ($configured['plenty_origin'] !== 'https://p43817.my.plentysystems.com' || $configured['operator_user_id'] !== 197 || $configured['ready_tag_id'] !== 141 || $configured['review_tag_id'] !== 354 || $configured['targets'] !== TranslationEngine::TARGETS) {
                throw new TranslationIssue('configuration','Unexpected account, languages or tags.');
            }
            $approved = $store->get($markerKey); $before = $store->get('job:42989741');
            if (!is_array($approved) || !is_array($before) || ($approved['source_hash'] ?? '') !== $expected || ($before['source_hash'] ?? '') !== $expected || ($before['candidate']['item_id'] ?? 0) !== 42989741 || ($before['candidate']['variation_id'] ?? 0) !== 38816 || ($before['candidate']['tagged_variation_ids'] ?? []) !== [38816]) {
                throw new TranslationIssue('review_required','Exact approved item and unchanged prepared source required.');
            }
            $report['before'] = array_intersect_key($before,array_flip(['status','phase','active_language','write_started']));
            if (($before['status'] ?? '') === 'complete') { $report['result'] = ['item_id'=>42989741,'status'=>'complete']; }
            else {
                $count = 0;
                foreach (($before['targets'] ?? []) as $target) {
                    if (array_keys($target['needed']) !== array_keys($target['changes'])) { throw new TranslationIssue('review_required','Every required field must already have a saved translation.'); }
                    $count += count($target['changes']);
                }
                if ($count !== 50 || empty($before['write_started'])) { throw new TranslationIssue('review_required','Expected the prepared 50-field partial write.'); }
                $oldLock = $store->get('global-lock');
                $report['previous_lock'] = $oldLock;
                if ($oldLock !== null) {
                    $lockTime = strtotime($oldLock['started'] ?? '');
                    $bounded = $store->get($boundedKey);
                    $boundedStart = strtotime($bounded['started'] ?? '');
                    $knownLegacy = $lockTime >= strtotime('2026-12-18T15:30:00Z') && $lockTime <= strtotime('2026-12-18T15:32:00Z');
                    $knownBounded = is_array($bounded) && ($bounded['source_hash'] ?? '') === $expected && $boundedStart >= $lockTime && $boundedStart-$lockTime <= 10;
                    $nightly = $store->get('nightly-run');
                    if (!$lockTime || time()-$lockTime < 600 || (!$knownLegacy && !$knownBounded) || NightlyBatch::inWindow(time()) || ($nightly['status'] ?? '') !== 'service_paused' || strtotime($nightly['updated_at'] ?? '') >= $lockTime) {
                        throw new TranslationIssue('lock_review','Only the identified, expired manual lock outside the nightly window may be recovered.');
                    }
                    foreach (($before['requests'] ?? []) as $fields) { foreach ($fields as $key) {
                        $request = $store->get($key); $cached = $store->get('cache:' . substr($key,8));
                        if (!is_array($request) || ($request['state'] ?? '') !== 'responded' || !is_array($cached) || !is_string($cached['text'] ?? null)) {
                            throw new TranslationIssue('request_review','All issued requests and paid response caches must be retained.');
                        }
                    } }
                    $rows = $db->query(StateEntry::class)->where('stateKey','=','global-lock')->get();
                    if (count($rows) !== 1) { throw new TranslationIssue('lock_review','Lock identity changed.'); }
                    $row = $rows[0]; if (is_array($row)) { $row = $db->find(StateEntry::class,$row['id']); }
                    if ($row->payload !== $oldLock || $store->get('job:42989741') !== $before) { throw new TranslationIssue('lock_review','Lock or item changed during review.'); }
                    if (!$db->delete($row)) { throw new TranslationIssue('lock_review','Expired lock could not be removed.'); }
                    $report['expired_lock_removed'] = true;
                }
                $store->acquire(); $locked = true; $lockStarted = gmdate('c');
                $store->put($boundedKey,['status'=>'running','started'=>$lockStarted,'source_hash'=>$expected]);
                // Include preliminary work in the deadline, leaving cleanup time.
                $http->setDeadline($started + 22);
                $gateway = pluginApp(Gateway::class,[$http]);
                $settings = $gateway->preflight($configured);
                $candidate = $before['candidate'];
                $review = RecoveryReview::inspect($store,$gateway,$settings,$candidate);
                $report['review'] = array_intersect_key($review,array_flip(['can_resume','issues','reusable_fields','missing_fields']));
                if (empty($review['can_resume']) || $review['missing_fields'] !== 0 || $review['reusable_fields'] !== 50) {
                    throw new TranslationIssue('review_required','Fresh recovery checks must permit only the retained translations.');
                }
                $engine = pluginApp(TranslationEngine::class,[$store,$gateway,$settings,function () use ($http) { $http->checkDeadline(); }]);
                $report['result'] = $engine->run($candidate,true);
                if (($report['result']['status'] ?? '') === 'complete') {
                    $store->put($markerKey,$report['result']+['at'=>gmdate('c'),'source_hash'=>$expected]);
                    $store->put('last-result',$report['result']+['at'=>gmdate('c'),'kind'=>'approved_bounded_recovery']);
                }
            }
        } catch (\Throwable $error) {
            $report['issue'] = TranslationIssue::details($error);
            $report['error_site'] = ['file'=>basename($error->getFile()),'line'=>$error->getLine()];
        } finally {
            $http->setDeadline(0);
            if ($locked) {
                try { $store->put($boundedKey,['status'=>$report['result']['status'] ?? 'paused','started'=>$lockStarted,'ended'=>gmdate('c'),'source_hash'=>$expected]); }
                catch (\Throwable $error) { $report['marker_issue'] = TranslationIssue::details($error); }
                finally { $store->release(); }
            }
        }
        try {
            $job = $store->get('job:42989741');
            $report['job'] = is_array($job) ? array_intersect_key($job,array_flip(['status','phase','write_started','failure','active_language','active_field','source_hash'])) : null;
            $report['lock'] = $store->get('global-lock'); $report['last_rejected_request'] = $http->lastRejectedRequest();
        } catch (\Throwable $error) { $report['inspection_issue'] = TranslationIssue::details($error); }
        $this->getLogger('BoundedResume42989741')->error('Approved bounded item resume result',['report_json'=>json_encode($report,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
}
