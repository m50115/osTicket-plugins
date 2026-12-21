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
        self::registerStaffEntry();
        Signal::connect('api', function ($dispatcher) use ($plugin, $config) {
            $dispatcher->append(
                url('^/workflow-web/v1(/.*)?$', function ($rest = null) use ($plugin, $config) {
                    return \OstWorkflowWeb\Pipeline::run($plugin, $config, $rest);
                })
            );
        });
    }

    /**
     * 1.1: adds "Workflow" to the staff "Applications" tab of the SCP through the core's own Application registry
     * (include/class.app.php); no core change. The href is derived from the installation root (ROOT_PATH), so a
     * subfolder install works; the Workflow web client lives at <root>/workflow/. Never throws, never touches
     * the portal, the API or cron: if the registry is unavailable it silently does nothing.
     * $desc/$root are injectable only for the CI test.
     */
    static function registerStaffEntry($root = null, $desc = 'Workflow') {
        try {
            if (!class_exists('Application', false) && defined('INCLUDE_DIR') && is_file(INCLUDE_DIR . 'class.app.php'))
                require_once(INCLUDE_DIR . 'class.app.php');
            if (!class_exists('Application', false) || !method_exists('Application', 'registerStaffApp'))
                return false;
            if ($root === null)
                $root = defined('ROOT_PATH') ? ROOT_PATH : '/';
            $root = '/' . trim((string) $root, '/');
            $href = ($root === '/' ? '' : $root) . '/workflow/';
            // registerStaffApp is an instance method of the core (it appends to a private static list)
            $app = new \Application();
            $app->registerStaffApp($desc, $href);
            return true;
        } catch (\Throwable $t) {
            error_log('[ost-workflow-web] staff menu entry skipped: ' . $t->getMessage());
            return false;
        }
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
