<?php
namespace WaldorfshopTranslationTask\Migrations;

use Plenty\Plugin\Log\Loggable;
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Core\TranslationIssue;
use WaldorfshopTranslations\Repositories\StateRepository;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\HttpClient;

/** User-approved single item execution; isolated unlinked set only. */
class ExecuteApprovedItem
{
    use Loggable;
    public function run(StateRepository $store, Gateway $gateway, HttpClient $http)
    {
        $report = ['item_id'=>42989741, 'at'=>gmdate('c'), 'scope'=>'single_article', 'result'=>null];
        $marker = 'manual:42989741:2026-12-18';
        $locked = false;
        try {
            if ($http->option('automaticEnabled', '0') !== '0' ||
                $http->option('writesAllowed', '0') !== '1' ||
                (int)$http->option('pilotItemId', '0') !== 42989741) {
                throw new TranslationIssue('configuration', 'Single-item execution requires automation off, saving on and the approved pilot ID.');
            }
            $store->acquire(); $locked = true;
            if ($store->get($marker) !== null) {
                $report['result'] = $store->get($marker);
            } else {
                $http->setDeadline(time() + 300);
                $settings = $gateway->preflight($http->settings());
                if ($settings['plenty_origin'] !== 'https://p43817.my.plentysystems.com' ||
                    $settings['operator_user_id'] !== 197 ||
                    $settings['ready_tag_id'] !== 141 || $settings['review_tag_id'] !== 354 ||
                    $settings['targets'] !== TranslationEngine::TARGETS) {
                    throw new TranslationIssue('configuration', 'Unexpected account or translation policy.');
                }
                $selected = null;
                foreach ($gateway->candidates() as $candidate) {
                    if ($candidate['item_id'] === 42989741) { $selected = $candidate; break; }
                }
                if ($selected === null || !in_array(38816, $selected['tagged_variation_ids'], true)) {
                    throw new TranslationIssue('trigger_missing', 'Approved article and main variant must have the trigger.');
                }
                $engine = pluginApp(TranslationEngine::class, [$store, $gateway, $settings, function () use ($http) { $http->checkDeadline(); }]);
                $fresh = $engine->plan($selected);
                $previous = $store->get('job:42989741');
                if (!is_array($previous) || $previous['status'] !== 'blocked' ||
                    !empty($previous['write_started']) || !empty($previous['tagging_started']) ||
                    $previous['source_hash'] === $fresh['source_hash'] || $fresh['conflicts']) {
                    throw new TranslationIssue('review_required', 'Expected unchanged, unwritten old blocked job and conflict-free new source.');
                }
                $store->put('archive:42989741:2026-12-18', $previous);
                $store->put($marker, ['status'=>'started', 'at'=>gmdate('c'), 'source_hash'=>$fresh['source_hash']]);
                // The normal engine replans an unwritten job when the source changes.
                // Existing paid field caches, validation, budgets and readback remain in force.
                $report['result'] = $engine->run($selected, true);
                $store->put($marker, $report['result'] + ['at'=>gmdate('c'), 'source_hash'=>$fresh['source_hash']]);
            }
        } catch (\Throwable $error) {
            $report['issue'] = TranslationIssue::details($error);
        } finally {
            $http->setDeadline(0);
            if ($locked) { $store->release(); }
        }
        try {
            $job = $store->get('job:42989741');
            $report['job'] = is_array($job) ? array_intersect_key($job, array_flip(['status','write_started','phase','failure','validation_error','conflicts','source_hash'])) : null;
            $report['candidate'] = is_array($job) ? ($job['candidate'] ?? null) : null;
            $report['last_nightly'] = $store->get('nightly-run');
        } catch (\Throwable $error) { $report['inspection_issue'] = TranslationIssue::details($error); }
        $this->getLogger('ManualItem42989741')->error('User-approved single article translation result', ['report_json'=>json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
}
