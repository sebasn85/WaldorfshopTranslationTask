<?php
namespace WaldorfshopTranslationTask\Migrations;
use Plenty\Plugin\Log\Loggable;
use WaldorfshopTranslations\Core\TranslationIssue;
use WaldorfshopTranslations\Repositories\StateRepository;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\HttpClient;
use WaldorfshopTranslations\Services\Runner;

/** Resume the already prepared, user-approved item after the permission repair. */
class CompletePreparedItem
{
    use Loggable;
    public function run(StateRepository $store, HttpClient $http)
    {
        $report = ['item_id'=>42989741, 'at'=>gmdate('c'), 'result'=>null];
        try {
            if ($http->option('automaticEnabled', '0') !== '0' || $http->option('writesAllowed', '0') !== '1' || (int)$http->option('pilotItemId', '0') !== 42989741) {
                throw new TranslationIssue('configuration', 'Requires automation off, saving on and approved item.');
            }
            $marker = $store->get('manual:42989741:2026-12-18');
            $job = $store->get('job:42989741');
            $expected = '3868b3e52063d564d82b6047a34af883637ef617cc6ae66b3fe989328ad40262';
            if (!is_array($marker) || !is_array($job) || ($marker['source_hash'] ?? '') !== $expected || ($job['source_hash'] ?? '') !== $expected || ($job['candidate']['item_id'] ?? 0) !== 42989741 || ($job['candidate']['variation_id'] ?? 0) !== 38816) {
                throw new TranslationIssue('review_required', 'Approved marker, unchanged prepared source and exact article required.');
            }
            if (($job['status'] ?? '') === 'complete') { $report['result'] = ['item_id'=>42989741, 'status'=>'complete']; }
            else {
                if (($job['status'] ?? '') !== 'paused' || ($job['phase'] ?? '') !== 'write' || empty($job['write_started']) || ($job['failure']['code'] ?? '') !== 'pause_service') {
                    throw new TranslationIssue('review_required', 'Expected paused, prepared partial write.');
                }
                // Share one HTTP instance so deadline and safe request metadata agree.
                $gateway = pluginApp(Gateway::class, [$http]);
                $runner = pluginApp(Runner::class, [$http, $gateway, $store]);
                $settings = $runner->settings();
                if ($settings['plenty_origin'] !== 'https://p43817.my.plentysystems.com' || $settings['operator_user_id'] !== 197 || $settings['ready_tag_id'] !== 141 || $settings['review_tag_id'] !== 354) {
                    throw new TranslationIssue('configuration', 'Unexpected account or tags.');
                }
                $review = $runner->recoveryPreview(42989741);
                $report['review'] = array_intersect_key($review, array_flip(['can_resume','issues','status']));
                if (empty($review['can_resume']) || !is_string($review['review_token'] ?? null)) {
                    throw new TranslationIssue('review_required', 'Current recovery checks must permit the prepared write.');
                }
                $report['result'] = $runner->recoveryResume(42989741, $review['review_token']);
            }
        } catch (\Throwable $error) {
            $report['issue'] = TranslationIssue::details($error);
            $report['error_site'] = ['file'=>basename($error->getFile()),'line'=>$error->getLine()];
        }
        try {
            $job = $store->get('job:42989741');
            $report['job'] = is_array($job) ? array_intersect_key($job, array_flip(['status','write_started','phase','failure','validation_error','source_hash','active_language','active_field'])) : null;
            $report['last_rejected_request'] = $http->lastRejectedRequest();
            $report['lock'] = $store->get('global-lock');
        } catch (\Throwable $error) { $report['inspection_issue'] = TranslationIssue::details($error); }
        $this->getLogger('CompletePrepared42989741')->error('Approved prepared-item resume result', ['report_json'=>json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
}
