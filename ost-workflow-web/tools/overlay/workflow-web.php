<?php
/**
 * ost-workflow-web — main plugin file (included by osTicket on EVERY request for every ost_plugin row).
 * Minimal and side-effect free; lib/ is lazy-loaded (PSR-0, namespace OstWorkflowWeb).
 */
require_once(INCLUDE_DIR . 'class.plugin.php');
require_once(__DIR__ . '/config.php');

class OstWorkflowWebPlugin extends Plugin {
    var $config_class = 'OstWorkflowWebConfig';

    function init() {}

    function bootstrap() {
        $plugin = $this;
        $config = $this->getConfig();
        Signal::connect('cron', array('OstWorkflowWebPlugin', 'purgeExpired'));
        Signal::connect('api', function ($dispatcher) use ($plugin, $config) {
            $dispatcher->append(
                url('^/workflow-web/v1(/.*)?$', function ($rest = null) use ($plugin, $config) {
                    return \OstWorkflowWeb\Pipeline::run($plugin, $config, $rest);
                })
            );
        });
    }

    static function purgeExpired() {
        try {
            \OstWorkflowWeb\Store::purge(true);
        } catch (\Throwable $t) {
            error_log('[ost-workflow-web] cron purge failed: ' . $t->getMessage());
        }
    }

    function isMultiInstance() { return false; }

    function enable() {
        try {
            return \OstWorkflowWeb\Store::install();
        } catch (\Throwable $t) {
            global $errors;
            if (is_array($errors))
                $errors['err'] = 'ost-workflow-web: could not create its table: ' . $t->getMessage();
            return false;
        }
    }
}
