<?php
namespace WaldorfshopTranslationTask\Migrations;
use Plenty\Plugin\Log\Loggable;
use WaldorfshopTranslations\Repositories\StateRepository;
use WaldorfshopTranslations\Services\Gateway;
use WaldorfshopTranslations\Services\HttpClient;
use WaldorfshopTranslations\Core\TranslationEngine;
use WaldorfshopTranslations\Core\TranslationIssue;
use WaldorfshopTranslations\Core\ProcessingPause;

/** Finalize tags only after a fresh 50-field readback of the approved item. */
class FinalizeApprovedItem
{
    use Loggable;
    public function run(StateRepository $store, HttpClient $http)
    {
        $started=time(); $locked=false; $eligible=false; $job=null;
        $expected='3868b3e52063d564d82b6047a34af883637ef617cc6ae66b3fe989328ad40262';
        $report=['item_id'=>42989741,'at'=>gmdate('c',$started),'scope'=>'readback_and_tags_only','result'=>null];
        try {
            if ($http->option('automaticEnabled','0') !== '0' || $http->option('writesAllowed','0') !== '1' || (int)$http->option('pilotItemId','0') !== 42989741) {
                throw new TranslationIssue('configuration','Approved item, saving on and automation off required.');
            }
            $configured=$http->settings();
            if ($configured['plenty_origin'] !== 'https://p43817.my.plentysystems.com' || $configured['operator_user_id'] !== 197 || $configured['ready_tag_id'] !== 141 || $configured['review_tag_id'] !== 354 || $configured['targets'] !== TranslationEngine::TARGETS) {
                throw new TranslationIssue('configuration','Unexpected account, languages or tags.');
            }
            $store->acquire(); $locked=true;
            $job=$store->get('job:42989741'); $approved=$store->get('manual:42989741:2026-12-18');
            if (!is_array($job) || !is_array($approved) || ($job['source_hash'] ?? '') !== $expected || ($approved['source_hash'] ?? '') !== $expected || ($job['candidate']['item_id'] ?? 0) !== 42989741 || ($job['candidate']['variation_id'] ?? 0) !== 38816 || ($job['candidate']['tagged_variation_ids'] ?? []) !== [38816]) {
                throw new TranslationIssue('review_required','Exact approved item and unchanged prepared source required.');
            }
            if (($job['status'] ?? '') !== 'complete') {
                if (($job['phase'] ?? '') !== 'tags' || empty($job['tagging_started']) || empty($job['write_started'])) {
                    throw new TranslationIssue('review_required','Only an already read-back item in the tag phase may be finalized.');
                }
                $eligible=true; $http->setDeadline($started+22);
                $gateway=pluginApp(Gateway::class,[$http]);
                $settings=$gateway->preflight($configured);
                if ($job['policy'] !== $settings['policy']) { throw new TranslationIssue('policy_changed','Translation policy changed after readback.'); }
                $engine=pluginApp(TranslationEngine::class,[$store,$gateway,$settings]);
                $fresh=$engine->plan($job['candidate']);
                if ($fresh['source_hash'] !== $expected || $fresh['conflicts']) { throw new TranslationIssue('source_changed','Source or tracked values changed after readback.'); }
                $baseline=$store->get('baseline:42989741'); $validated=0;
                foreach ($settings['targets'] as $lang=>$code) {
                    $current=$fresh['targets'][$lang]['before'];
                    foreach ($job['source'] as $field=>$source) {
                        if (!TranslationEngine::blank($source) && TranslationEngine::blank($current[$field] ?? '')) {
                            throw new TranslationIssue('incomplete_translation','Missing saved translation: '.$lang.':'.$field);
                        }
                    }
                    foreach ($job['targets'][$lang]['changes'] as $field=>$value) {
                        TranslationEngine::validate($job['source'][$field],$value,$field);
                        $record=$baseline[$lang][$field] ?? null;
                        if (!TranslationEngine::sameStoredText($field,$current[$field] ?? '',$value) || !is_array($record) || $record['source'] !== $job['source'][$field] || !TranslationEngine::sameStoredText($field,$record['target'],$value)) {
                            throw new TranslationIssue('readback_mismatch','Current text and verified baseline must match: '.$lang.':'.$field);
                        }
                        $validated++;
                    }
                }
                if ($validated !== 50) { throw new TranslationIssue('review_required','Expected exactly 50 verified fields.'); }
                $report['validated_fields']=$validated; $report['languages']=array_keys($settings['targets']);
                // These methods verify both tag mutations by reading them back.
                $gateway->addReviewTag(38816); $gateway->removeTrigger(38816);
                $job['status']='complete';
                unset($job['error'],$job['failure'],$job['validation_error'],$job['active_language'],$job['active_field']);
                $store->put('job:42989741',$job);
                $store->put('manual:42989741:2026-12-18',['item_id'=>42989741,'status'=>'complete','source_hash'=>$expected,'at'=>gmdate('c')]);
                $store->put('last-result',['item_id'=>42989741,'status'=>'complete','kind'=>'approved_single_item_finalize','at'=>gmdate('c')]);
            }
            $report['result']=['item_id'=>42989741,'status'=>'complete'];
        } catch (\Throwable $error) {
            $report['issue']=TranslationIssue::details($error);
            $report['error_site']=['file'=>basename($error->getFile()),'line'=>$error->getLine()];
            if ($locked && $eligible && is_array($job) && ($job['status'] ?? '') !== 'complete') {
                try {
                    $job['status']=$error instanceof ProcessingPause ? 'paused' : 'blocked';
                    $job['failure']=$report['issue']+['phase'=>'tags','at'=>gmdate('c')]; $job['error']=$job['failure']['message'];
                    $store->put('job:42989741',$job);
                } catch (\Throwable $checkpointError) { $report['checkpoint_issue']=TranslationIssue::details($checkpointError); }
            }
        } finally { $http->setDeadline(0); if ($locked) { $store->release(); } }
        try {
            $job=$store->get('job:42989741');
            $report['job']=is_array($job) ? array_intersect_key($job,array_flip(['status','phase','write_started','failure','source_hash'])) : null;
            $report['lock']=$store->get('global-lock'); $report['last_rejected_request']=$http->lastRejectedRequest();
        } catch (\Throwable $error) { $report['inspection_issue']=TranslationIssue::details($error); }
        $this->getLogger('FinalizeApproved42989741')->error('Approved item final readback and tag result',['report_json'=>json_encode($report,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }
}
