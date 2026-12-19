<?php
// ost-workflow-web options: V1's config without the Bearer-token settings (signing secret, token lifetime).
require_once(INCLUDE_DIR . 'class.forms.php');

class OstWorkflowWebConfig extends PluginConfig {

    // Bump when PluginConfig keys or the plumbing table change.
    const SCHEMA_VERSION = 1;

    function getOptions() {
        return array(
            'default_dept_id' => new TextboxField(array(
                'label'    => __('Default department id for new tickets'),
                'hint'     => __('Empty = the request must send it explicitly (422 otherwise).'),
                'required' => false,
                'configuration' => array('size' => 6, 'length' => 6),
            )),
            'default_topic_id' => new TextboxField(array(
                'label'    => __('Default help topic id for new tickets'),
                'hint'     => __('Empty = the request must send it explicitly (422 otherwise).'),
                'required' => false,
                'configuration' => array('size' => 6, 'length' => 6),
            )),
            'max_files_per_note' => new TextboxField(array(
                'label'    => __('Max attachments per note/reply'),
                'default'  => '5',
                'required' => true,
                'configuration' => array('size' => 4, 'length' => 3),
            )),
            'max_file_bytes' => new TextboxField(array(
                'label'    => __('Max bytes per uploaded file'),
                'default'  => '1048576',
                'required' => true,
                'configuration' => array('size' => 10, 'length' => 10),
            )),
            'min_text_with_pdf' => new TextboxField(array(
                'label'    => __('Minimum text characters when a PDF is attached'),
                'hint'     => __('A note or reply that carries a PDF must explain it to the reader (what it is, what to expect). 0 disables the rule.'),
                'default'  => '15',
                'required' => true,
                'configuration' => array('size' => 4, 'length' => 3),
            )),
            'limit_mail_per_hour' => new TextboxField(array(
                'label'    => __('Max messages e-mailed to customers per agent per hour'),
                'hint'     => __('Public replies with notify and tickets created with notify. Caps the damage of a hijacked session. 0 disables the limit.'),
                'default'  => '100',
                'required' => false,
                'configuration' => array('size' => 5, 'length' => 5),
            )),
            'limit_uploads_per_hour' => new TextboxField(array(
                'label'    => __('Max file uploads per agent per hour'),
                'hint'     => __('0 disables the limit.'),
                'default'  => '200',
                'required' => false,
                'configuration' => array('size' => 5, 'length' => 5),
            )),
            'limit_pdf_per_hour' => new TextboxField(array(
                'label'    => __('Max ticket PDFs per agent per hour'),
                'hint'     => __('0 disables the limit.'),
                'default'  => '60',
                'required' => false,
                'configuration' => array('size' => 5, 'length' => 5),
            )),
            'limit_lookups_per_hour' => new TextboxField(array(
                'label'    => __('Max contact/organization searches per agent per hour (agents without directory access)'),
                'hint'     => __('0 disables the limit.'),
                'default'  => '300',
                'required' => false,
                'configuration' => array('size' => 5, 'length' => 5),
            )),
            'trusted_proxies' => new TextboxField(array(
                'label'    => __('Trusted proxy IPs / CIDRs (comma separated)'),
                'hint'     => __('X-Forwarded-For is honoured only from these addresses (used to record the real client address of notes, replies and tasks).'),
                'required' => false,
                'configuration' => array('size' => 60, 'length' => 250),
            )),
            'installed_equipment_list_id' => new TextboxField(array(
                'label'    => __('Custom list id of "Installed Equipment"'),
                'hint'     => __('Read by GET /lists/roles (semantic role resolver of the Installed Equipment list). Empty = that route answers 503 not_configured.'),
                'required' => false,
                'configuration' => array('size' => 6, 'length' => 6),
            )),
            'modules' => new TextboxField(array(
                'label'    => __('Enabled app modules (comma separated)'),
                'default'  => 'tickets,contacts,support',
                'required' => false,
                'configuration' => array('size' => 80, 'length' => 250),
            )),
            'brand_name' => new TextboxField(array(
                'label'    => __('Brand name'),
                'required' => false,
                'configuration' => array('size' => 40, 'length' => 60),
            )),
            'brand_color' => new TextboxField(array(
                'label'    => __('Brand color (#RRGGBB)'),
                'required' => false,
                'configuration' => array('size' => 10, 'length' => 7),
            )),
        );
    }

    function pre_save(&$config, &$errors) {
        global $msg;
        foreach (array('max_files_per_note','max_file_bytes') as $k)
            if (isset($config[$k]) && (!ctype_digit((string) $config[$k]) || (int) $config[$k] < 1))
                $errors[$k] = __('Must be a positive integer');
        foreach (array('min_text_with_pdf','limit_mail_per_hour','limit_uploads_per_hour','limit_pdf_per_hour','limit_lookups_per_hour') as $k)
            if (isset($config[$k]) && $config[$k] !== '' && !ctype_digit((string) $config[$k]))
                $errors[$k] = __('Must be 0 or a positive integer');
        foreach (array('default_dept_id','default_topic_id','installed_equipment_list_id') as $k)
            if (!empty($config[$k]) && !ctype_digit((string) $config[$k]))
                $errors[$k] = __('Must be a numeric id');
        if (!empty($config['brand_color']) && !preg_match('/^#[0-9A-Fa-f]{6}$/', $config['brand_color']))
            $errors['brand_color'] = __('Use the form #RRGGBB');
        if (!$errors)
            $msg = __('Configuration updated successfully');
        return !$errors;
    }
}
