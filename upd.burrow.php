<?php

require PATH_THIRD . 'burrow/config.php';

use ExpressionEngine\Service\Addon\Installer;

class Burrow_upd extends Installer
{
    public $version = BURROW_VERSION;

    private string $moduleName = BURROW_MOD;

    public function __construct()
    {
        parent::__construct();
        ee()->load->dbforge();
    }

    public function install(): bool
    {
        ee()->db->insert('modules', [
            'module_name' => $this->moduleName,
            'module_version' => $this->version,
            'has_cp_backend' => 'y',
            'has_publish_fields' => 'n',
        ]);

        $this->createTables();
        $this->registerActions();
        $this->registerExtension();

        return true;
    }

    public function uninstall(): bool
    {
        $query = ee()->db->get_where('modules', ['module_name' => $this->moduleName]);
        if ($query->num_rows() > 0) {
            ee()->db->where('module_id', $query->row('module_id'))->delete('module_member_roles');
        }

        ee()->db->where('module_name', $this->moduleName)->delete('modules');
        ee()->db->where('class', $this->moduleName)->delete('actions');
        ee()->db->where('class', $this->moduleName . '_ext')->delete('extensions');

        foreach (['burrow_event_logs', 'burrow_outbox_sent', 'burrow_outbox', 'burrow_runtime_state'] as $table) {
            ee()->dbforge->drop_table($table);
        }

        return true;
    }

    public function update($current = ''): bool
    {
        if ($current === '' || $current === $this->version) {
            return false;
        }

        $this->createTables();
        $this->registerActions();
        $this->registerExtension();

        return true;
    }

    private function createTables(): void
    {
        if (!ee()->db->table_exists('burrow_runtime_state')) {
            ee()->dbforge->add_field([
                'id' => ['type' => 'int', 'constraint' => 10, 'unsigned' => true, 'auto_increment' => true],
                'connectionBaseUrl' => ['type' => 'text', 'null' => true],
                'connectionApiKey' => ['type' => 'text', 'null' => true],
                'selectedIntegrations' => ['type' => 'text', 'null' => true],
                'capabilities' => ['type' => 'text', 'null' => true],
                'integrationSettings' => ['type' => 'text', 'null' => true],
                'onboardingStep' => ['type' => 'varchar', 'constraint' => 50, 'default' => 'connection'],
                'onboardingCompleted' => ['type' => 'tinyint', 'constraint' => 1, 'default' => 0],
                'siteStates' => ['type' => 'longtext', 'null' => true],
                'projectId' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'clientId' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'organizationId' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'projectSourceId' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'sourceIds' => ['type' => 'text', 'null' => true],
                'sdkState' => ['type' => 'text', 'null' => true],
                'ingestionKey' => ['type' => 'text', 'null' => true],
                'burrowProject' => ['type' => 'text', 'null' => true],
                'lastSnapshot' => ['type' => 'text', 'null' => true],
                'dateCreated' => ['type' => 'datetime', 'null' => false],
                'dateUpdated' => ['type' => 'datetime', 'null' => false],
            ]);
            ee()->dbforge->add_key('id', true);
            ee()->dbforge->create_table('burrow_runtime_state');
        }

        if (!ee()->db->table_exists('burrow_outbox')) {
            ee()->dbforge->add_field([
                'id' => ['type' => 'char', 'constraint' => 32],
                'event_key' => ['type' => 'varchar', 'constraint' => 191],
                'channel' => ['type' => 'varchar', 'constraint' => 50, 'null' => true],
                'event_name' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'status' => ['type' => 'varchar', 'constraint' => 16, 'default' => 'pending'],
                'attempt_count' => ['type' => 'int', 'constraint' => 10, 'unsigned' => true, 'default' => 0],
                'max_attempts' => ['type' => 'int', 'constraint' => 10, 'unsigned' => true, 'default' => 6],
                'payload' => ['type' => 'longtext'],
                'project_id' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'site_id' => ['type' => 'int', 'constraint' => 10, 'unsigned' => true, 'null' => true],
                'last_error' => ['type' => 'text', 'null' => true],
                'next_attempt_at' => ['type' => 'datetime', 'null' => true],
                'sent_at' => ['type' => 'datetime', 'null' => true],
                'created_at' => ['type' => 'datetime'],
                'updated_at' => ['type' => 'datetime'],
            ]);
            ee()->dbforge->add_key('id', true);
            ee()->dbforge->add_key('event_key', false, true);
            ee()->dbforge->create_table('burrow_outbox');
        }

        if (!ee()->db->table_exists('burrow_outbox_sent')) {
            ee()->dbforge->add_field([
                'event_key' => ['type' => 'varchar', 'constraint' => 191],
                'sent_at' => ['type' => 'datetime'],
            ]);
            ee()->dbforge->add_key('event_key', true);
            ee()->dbforge->create_table('burrow_outbox_sent');
        }

        if (!ee()->db->table_exists('burrow_event_logs')) {
            ee()->dbforge->add_field([
                'id' => ['type' => 'int', 'constraint' => 10, 'unsigned' => true, 'auto_increment' => true],
                'type' => ['type' => 'varchar', 'constraint' => 32, 'default' => 'info'],
                'provider' => ['type' => 'varchar', 'constraint' => 100, 'null' => true],
                'channel' => ['type' => 'varchar', 'constraint' => 50, 'null' => true],
                'eventKey' => ['type' => 'varchar', 'constraint' => 191, 'null' => true],
                'message' => ['type' => 'text', 'null' => true],
                'context' => ['type' => 'text', 'null' => true],
                'dateCreated' => ['type' => 'datetime'],
                'dateUpdated' => ['type' => 'datetime'],
            ]);
            ee()->dbforge->add_key('id', true);
            ee()->dbforge->create_table('burrow_event_logs');
        }
    }

    private function registerActions(): void
    {
        $actions = [
            ['method' => 'stack_snapshot', 'csrf_exempt' => 1],
            ['method' => 'process_outbox', 'csrf_exempt' => 1],
        ];

        foreach ($actions as $action) {
            $exists = ee()->db->get_where('actions', [
                'class' => $this->moduleName,
                'method' => $action['method'],
            ])->num_rows();
            if ($exists > 0) {
                continue;
            }
            ee()->db->insert('actions', [
                'class' => $this->moduleName,
                'method' => $action['method'],
                'csrf_exempt' => $action['csrf_exempt'],
            ]);
        }
    }

    private function registerExtension(): void
    {
        if (!class_exists('Burrow_ext')) {
            require PATH_THIRD . 'burrow/ext.burrow.php';
        }
        $ext = new Burrow_ext();
        if (method_exists($ext, 'activate_extension')) {
            $ext->activate_extension();
        }
    }
}
