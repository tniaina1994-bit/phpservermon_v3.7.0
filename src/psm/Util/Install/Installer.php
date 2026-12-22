<?php

/**
 * PHP Server Monitor
 * Monitor your servers and websites.
 *
 * This file is part of PHP Server Monitor.
 * PHP Server Monitor is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * PHP Server Monitor is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with PHP Server Monitor.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @package     phpservermon
 * @author      Pepijn Over <pep@mailbox.org>
 * @copyright   Copyright (c) 2008-2017 Pepijn Over <pep@mailbox.org>
 * @license     http://www.gnu.org/licenses/gpl.txt GNU GPL v3
 * @version     Release: @package_version@
 * @link        http://www.phpservermonitor.org/
 * @since       phpservermon 2.1.0
 **/

namespace psm\Util\Install;

use psm\Service\Database;

/**
 * Installer class.
 *
 * Executes the queries to install/upgrade phpservermon.
 * Supports PostgreSQL and MySQL/MariaDB.
 */
class Installer
{

    /**
     * Database service
     * @var \psm\Service\Database $db
     */
    protected $db;

    /**
     * Log callback
     * @var callable $logger
     */
    protected $logger;

    /**
     * Log of executed queries
     * @var array $queries
     */
    protected $queries = array();

    /**
     * Cached table definitions for the current driver
     * @var array|null $table_definitions
     */
    protected $table_definitions;

    /**
     * Open a new installer instance
     * @param \psm\Service\Database $db
     * @param callable $logger
     */
    public function __construct(Database $db, $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger;
    }

    /**
     * Check if an upgrade is required for the current version.
     * @return boolean
     * @see upgrade()
     */
    public function isUpgradeRequired()
    {
        $version_db = psm_get_conf('version');

        if (version_compare(PSM_VERSION, $version_db, '==')) {
            // version is up to date
            return false;
        }

        // different DB version, check if the version requires any changes
        if (version_compare($version_db, PSM_VERSION, '<')) {
            return true;
        } else {
            // change database version to current version so this check won't be required next time
            psm_update_conf('version', PSM_VERSION);
        }
        return false;
    }

    /**
     * Log a message to the logger callable (if any)
     * @param string|array $msg
     * @return \psm\Util\Install\Installer
     */
    protected function log($msg)
    {
        if (is_callable($this->logger)) {
            $msg = (!is_array($msg)) ? array($msg) : $msg;

            foreach ($msg as $m) {
                call_user_func($this->logger, $m);
            }
        }
        return $this;
    }

    /**
     * Execute one or more queries. Does no fetching or anything, so execute only.
     * @param string|array $query
     * @return \psm\Util\Install\Installer
     */
    protected function execSQL($query)
    {
        $query = (!is_array($query)) ? array($query) : $query;

        foreach ($query as $q) {
            $this->queries[] = $q;
            $this->db->exec($q);
        }
        return $this;
    }

    /**
     * Quote a database identifier for the active driver
     * @param string $identifier
     * @return string
     */
    protected function quoteIdentifier($identifier)
    {
        return $this->db->quoteIdentifier($identifier);
    }

    /**
     * Quote a full table name (with prefix)
     * @param string $suffix table name without prefix
     * @return string
     */
    protected function table($suffix)
    {
        return $this->quoteIdentifier(PSM_DB_PREFIX . $suffix);
    }

    /**
     * Auto-increment integer primary key definition
     * @return string
     */
    protected function autoIncrementDefinition()
    {
        return $this->db->isPostgreSQL() ? 'serial NOT NULL' : 'int NOT NULL AUTO_INCREMENT';
    }

    /**
     * Timestamp column type
     * @return string
     */
    protected function timestampType()
    {
        return $this->db->isPostgreSQL() ? 'timestamp' : 'datetime';
    }

    /**
     * Nullable text column definition
     * @return string
     */
    protected function nullableTextDefinition()
    {
        // MySQL does not allow a default value on TEXT columns
        return $this->db->isPostgreSQL() ? 'text NULL DEFAULT NULL' : 'text NULL';
    }

    /**
     * Table options for CREATE TABLE
     * @return string
     */
    protected function tableOptions()
    {
        if ($this->db->isPostgreSQL()) {
            return '';
        }
        return ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    /**
     * Build a PRIMARY KEY table constraint
     * @param array $columns
     * @return string
     */
    protected function primaryKey(array $columns)
    {
        $quoted = array();
        foreach ($columns as $column) {
            $quoted[] = $this->quoteIdentifier($column);
        }
        return 'PRIMARY KEY (' . implode(', ', $quoted) . ')';
    }

    /**
     * Build a UNIQUE table constraint
     * @param string $name
     * @param array $columns
     * @return string
     */
    protected function uniqueConstraint($name, array $columns)
    {
        $quoted = array();
        foreach ($columns as $column) {
            $quoted[] = $this->quoteIdentifier($column);
        }
        return 'CONSTRAINT ' . $this->quoteIdentifier($name) . ' UNIQUE (' . implode(', ', $quoted) . ')';
    }

    /**
     * Build a CREATE TABLE statement
     * @param string $suffix table name without prefix
     * @param array $columns column name => definition
     * @param array $constraints table constraints
     * @return string
     */
    protected function buildCreateTableSQL($suffix, array $columns, array $constraints = array())
    {
        $lines = array();
        foreach ($columns as $column => $definition) {
            $lines[] = '    ' . $this->quoteIdentifier($column) . ' ' . $definition;
        }
        foreach ($constraints as $constraint) {
            $lines[] = '    ' . $constraint;
        }
        return 'CREATE TABLE IF NOT EXISTS ' . $this->table($suffix) . " (\n" .
            implode(",\n", $lines) . "\n)" . $this->tableOptions() . ';';
    }

    /**
     * Get all CREATE TABLE statements for the active driver
     * @param boolean $reload
     * @return array full table name => SQL
     */
    protected function getTableDefinitions($reload = false)
    {
        if ($this->table_definitions !== null && !$reload) {
            return $this->table_definitions;
        }

        $id = $this->autoIncrementDefinition();
        $ts = $this->timestampType();
        $nt = $this->nullableTextDefinition();

        $tables = array();
        $tables[PSM_DB_PREFIX . 'config'] = $this->buildCreateTableSQL('config', array(
            'key' => 'varchar(255) NOT NULL',
            'value' => 'varchar(255) NOT NULL',
        ), array(
            $this->primaryKey(array('key')),
        ));
        $tables[PSM_DB_PREFIX . 'users'] = $this->buildCreateTableSQL('users', array(
            'user_id' => $id,
            'user_name' => 'varchar(64) NOT NULL',
            'password' => "varchar(255) NOT NULL DEFAULT ''",
            'password_reset_hash' => 'varchar(64) DEFAULT NULL',
            'password_reset_timestamp' => 'bigint DEFAULT NULL',
            'rememberme_token' => 'varchar(64) DEFAULT NULL',
            'level' => 'smallint NOT NULL DEFAULT 20',
            'name' => "varchar(255) NOT NULL DEFAULT ''",
            'mobile' => "varchar(15) NOT NULL DEFAULT ''",
            'discord' => "varchar(255) NOT NULL DEFAULT ''",
            'pushover_key' => "varchar(255) NOT NULL DEFAULT ''",
            'pushover_device' => "varchar(255) NOT NULL DEFAULT ''",
            'webhook_url' => "varchar(255) NOT NULL DEFAULT ''",
            'webhook_json' => "varchar(255) NOT NULL DEFAULT '{\"text\":\"servermon: #message\"}'",
            'telegram_id' => "varchar(255) NOT NULL DEFAULT ''",
            'jabber' => "varchar(255) NOT NULL DEFAULT ''",
            'email' => "varchar(255) NOT NULL DEFAULT ''",
        ), array(
            $this->primaryKey(array('user_id')),
            $this->uniqueConstraint('unique_username', array('user_name')),
        ));
        $tables[PSM_DB_PREFIX . 'users_preferences'] = $this->buildCreateTableSQL('users_preferences', array(
            'user_id' => 'integer NOT NULL',
            'key' => 'varchar(255) NOT NULL',
            'value' => 'varchar(255) NOT NULL',
        ), array(
            $this->primaryKey(array('user_id', 'key')),
        ));
        $tables[PSM_DB_PREFIX . 'users_servers'] = $this->buildCreateTableSQL('users_servers', array(
            'user_id' => 'integer NOT NULL',
            'server_id' => 'integer NOT NULL',
        ), array(
            $this->primaryKey(array('user_id', 'server_id')),
        ));
        $tables[PSM_DB_PREFIX . 'log'] = $this->buildCreateTableSQL('log', array(
            'log_id' => $id,
            'server_id' => 'integer NOT NULL',
            'type' => 'varchar(50) NOT NULL',
            'message' => 'text NOT NULL',
            'datetime' => $ts . ' NOT NULL DEFAULT CURRENT_TIMESTAMP',
        ), array(
            $this->primaryKey(array('log_id')),
        ));
        $tables[PSM_DB_PREFIX . 'log_users'] = $this->buildCreateTableSQL('log_users', array(
            'log_id' => 'integer NOT NULL',
            'user_id' => 'integer NOT NULL',
        ), array(
            $this->primaryKey(array('log_id', 'user_id')),
        ));
        $tables[PSM_DB_PREFIX . 'servers'] = $this->buildCreateTableSQL('servers', array(
            'server_id' => $id,
            'ip' => 'varchar(500) NOT NULL',
            'port' => 'integer NOT NULL',
            'request_method' => 'varchar(50) NULL',
            'label' => 'varchar(255) NOT NULL',
            'type' => "varchar(20) NOT NULL DEFAULT 'service'",
            'pattern' => "varchar(255) NOT NULL DEFAULT ''",
            'pattern_online' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'post_field' => 'varchar(255) NULL',
            'redirect_check' => "varchar(3) NOT NULL DEFAULT 'bad'",
            'allow_http_status' => "varchar(255) NOT NULL DEFAULT ''",
            'header_name' => "varchar(255) NOT NULL DEFAULT ''",
            'header_value' => "varchar(255) NOT NULL DEFAULT ''",
            'status' => "varchar(3) NOT NULL DEFAULT 'on'",
            'error' => 'varchar(255) NULL',
            'rtime' => 'double precision NULL',
            'last_online' => $ts . ' NULL',
            'last_offline' => $ts . ' NULL',
            'last_offline_duration' => 'varchar(255) NULL',
            'last_check' => $ts . ' NULL',
            'active' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'email' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'sms' => "varchar(3) NOT NULL DEFAULT 'no'",
            'discord' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'pushover' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'webhook' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'telegram' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'jabber' => "varchar(3) NOT NULL DEFAULT 'yes'",
            'warning_threshold' => 'integer NOT NULL DEFAULT 1',
            'warning_threshold_counter' => 'integer NOT NULL DEFAULT 0',
            'ssl_cert_expiry_days' => 'integer NOT NULL DEFAULT 0',
            'ssl_cert_expired_time' => 'varchar(255) NULL',
            'timeout' => 'integer NULL DEFAULT NULL',
            'check_interval' => 'integer NOT NULL DEFAULT 1',
            'max_response_time' => 'integer NOT NULL DEFAULT 0',
            'dns_record_type' => "varchar(10) NOT NULL DEFAULT 'A'",
            'website_username' => 'varchar(255) DEFAULT NULL',
            'website_password' => 'varchar(255) DEFAULT NULL',
            'last_error' => 'varchar(255) DEFAULT NULL',
            'last_error_output' => $nt,
            'last_output' => $nt,
            'custom_header' => $nt,
        ), array(
            $this->primaryKey(array('server_id')),
        ));
        $tables[PSM_DB_PREFIX . 'servers_uptime'] = $this->buildCreateTableSQL('servers_uptime', array(
            'servers_uptime_id' => $id,
            'server_id' => 'integer NOT NULL',
            'date' => $ts . ' NOT NULL',
            'status' => 'smallint NOT NULL',
            'latency' => 'double precision DEFAULT NULL',
        ), array(
            $this->primaryKey(array('servers_uptime_id')),
        ));
        $tables[PSM_DB_PREFIX . 'servers_history'] = $this->buildCreateTableSQL('servers_history', array(
            'servers_history_id' => $id,
            'server_id' => 'integer NOT NULL',
            'date' => 'date NOT NULL',
            'latency_min' => 'double precision NOT NULL',
            'latency_avg' => 'double precision NOT NULL',
            'latency_max' => 'double precision NOT NULL',
            'checks_total' => 'integer NOT NULL',
            'checks_failed' => 'integer NOT NULL',
        ), array(
            $this->primaryKey(array('servers_history_id')),
            $this->uniqueConstraint('server_id_date', array('server_id', 'date')),
        ));

        $this->table_definitions = $tables;
        return $tables;
    }

    /**
     * Create a table if it does not exist yet
     * @param string $suffix table name without prefix
     * @param boolean $log
     * @return boolean TRUE when table was created
     */
    protected function createTableIfNotExists($suffix, $log = true)
    {
        $name = PSM_DB_PREFIX . $suffix;
        if ($this->db->ifTableExists($name)) {
            if ($log) {
                $this->log('Table ' . $name . ' already exists in your database!');
            }
            return false;
        }
        $definitions = $this->getTableDefinitions();
        $this->execSQL($definitions[$name]);
        if ($log) {
            $this->log('Table ' . $name . ' added.');
        }
        return true;
    }

    /**
     * Check if a column exists
     * @param string $table_suffix
     * @param string $column
     * @return boolean
     */
    protected function ifColumnExists($table_suffix, $column)
    {
        $schema = $this->db->isMySQL() ? 'DATABASE()' : 'current_schema()';
        $rows = $this->db->execute(
            "SELECT COUNT(*) AS cnt
            FROM information_schema.columns
            WHERE table_schema = {$schema}
                AND table_name = ?
                AND column_name = ?",
            array(PSM_DB_PREFIX . $table_suffix, $column)
        );
        return !empty($rows) && (int) $rows[0]['cnt'] > 0;
    }

    /**
     * Check if an index exists for a table
     * @param string $table_suffix
     * @param string $index_name
     * @return boolean
     */
    protected function ifIndexExists($table_suffix, $index_name)
    {
        $table = PSM_DB_PREFIX . $table_suffix;
        if ($this->db->isMySQL()) {
            $rows = $this->db->execute(
                "SELECT COUNT(*) AS cnt
                FROM information_schema.statistics
                WHERE table_schema = DATABASE()
                    AND table_name = ?
                    AND index_name = ?",
                array($table, $index_name)
            );
        } else {
            $rows = $this->db->execute(
                "SELECT COUNT(*) AS cnt
                FROM pg_indexes
                WHERE schemaname = current_schema()
                    AND tablename = ?
                    AND indexname = ?",
                array($table, $index_name)
            );
        }
        return !empty($rows) && (int) $rows[0]['cnt'] > 0;
    }

    /**
     * Check if a table has a primary key
     * @param string $table_suffix
     * @return boolean
     */
    protected function ifPrimaryKeyExists($table_suffix)
    {
        return !empty($this->getPrimaryKeyColumns($table_suffix));
    }

    /**
     * Get the ordered list of primary key columns for a table
     * @param string $table_suffix
     * @return array
     */
    protected function getPrimaryKeyColumns($table_suffix)
    {
        $table = PSM_DB_PREFIX . $table_suffix;
        if ($this->db->isMySQL()) {
            $rows = $this->db->execute(
                "SELECT COLUMN_NAME AS column_name
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = ?
                    AND CONSTRAINT_NAME = 'PRIMARY'
                ORDER BY ORDINAL_POSITION",
                array($table)
            );
        } else {
            $rows = $this->db->execute(
                "SELECT kcu.column_name
                FROM information_schema.table_constraints tc
                JOIN information_schema.key_column_usage kcu
                    ON tc.constraint_name = kcu.constraint_name
                    AND tc.table_schema = kcu.table_schema
                WHERE tc.constraint_type = 'PRIMARY KEY'
                    AND tc.table_schema = current_schema()
                    AND tc.table_name = ?
                ORDER BY kcu.ordinal_position",
                array($table)
            );
        }
        $columns = array();
        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            if (isset($row['column_name'])) {
                $columns[] = $row['column_name'];
            }
        }
        return $columns;
    }

    /**
     * Add a primary key to a table
     * @param string $table_suffix
     * @param array $columns
     * @return \psm\Util\Install\Installer
     */
    protected function addPrimaryKey($table_suffix, array $columns)
    {
        $this->execSQL(
            'ALTER TABLE ' . $this->table($table_suffix) .
            ' ADD ' . $this->primaryKey($columns) . ';'
        );
        return $this;
    }

    /**
     * Drop the primary key of a table if it exists
     * @param string $table_suffix
     * @return \psm\Util\Install\Installer
     */
    protected function dropPrimaryKeyIfExists($table_suffix)
    {
        if (!$this->ifPrimaryKeyExists($table_suffix)) {
            return $this;
        }
        if ($this->db->isMySQL()) {
            $this->execSQL('ALTER TABLE ' . $this->table($table_suffix) . ' DROP PRIMARY KEY;');
            return $this;
        }
        $rows = $this->db->execute(
            "SELECT constraint_name
            FROM information_schema.table_constraints
            WHERE table_schema = current_schema()
                AND table_name = ?
                AND constraint_type = 'PRIMARY KEY'",
            array(PSM_DB_PREFIX . $table_suffix)
        );
        if (!empty($rows[0]['constraint_name'])) {
            $this->execSQL(
                'ALTER TABLE ' . $this->table($table_suffix) .
                ' DROP CONSTRAINT ' . $this->quoteIdentifier($rows[0]['constraint_name']) . ';'
            );
        }
        return $this;
    }

    /**
     * Make sure a table has exactly the requested primary key columns
     * @param string $table_suffix
     * @param array $columns
     * @return \psm\Util\Install\Installer
     */
    protected function ensurePrimaryKey($table_suffix, array $columns)
    {
        $current = $this->getPrimaryKeyColumns($table_suffix);
        if ($current === array_values($columns)) {
            return $this;
        }
        if (!empty($current)) {
            $this->dropPrimaryKeyIfExists($table_suffix);
        }
        $this->addPrimaryKey($table_suffix, $columns);
        return $this;
    }

    /**
     * Add a column if it does not exist yet
     * @param string $table_suffix
     * @param string $column
     * @param string $definition
     * @return \psm\Util\Install\Installer
     */
    protected function addColumnIfNotExists($table_suffix, $column, $definition)
    {
        if ($this->ifColumnExists($table_suffix, $column)) {
            return $this;
        }
        $this->execSQL(
            'ALTER TABLE ' . $this->table($table_suffix) .
            ' ADD COLUMN ' . $this->quoteIdentifier($column) . ' ' . $definition . ';'
        );
        return $this;
    }

    /**
     * Drop a column if it exists
     * @param string $table_suffix
     * @param string $column
     * @return \psm\Util\Install\Installer
     */
    protected function dropColumnIfExists($table_suffix, $column)
    {
        if (!$this->ifColumnExists($table_suffix, $column)) {
            return $this;
        }
        $this->execSQL(
            'ALTER TABLE ' . $this->table($table_suffix) .
            ' DROP COLUMN ' . $this->quoteIdentifier($column) . ';'
        );
        return $this;
    }

    /**
     * Create an index if it does not exist yet
     * @param string $table_suffix
     * @param string $index_name
     * @param array $columns
     * @param boolean $unique
     * @return \psm\Util\Install\Installer
     */
    protected function createIndexIfNotExists($table_suffix, $index_name, array $columns, $unique = false)
    {
        if ($this->ifIndexExists($table_suffix, $index_name)) {
            return $this;
        }
        $quoted = array();
        foreach ($columns as $column) {
            $quoted[] = $this->quoteIdentifier($column);
        }
        $this->execSQL(
            'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ' .
            $this->quoteIdentifier($index_name) . ' ON ' .
            $this->table($table_suffix) . ' (' . implode(', ', $quoted) . ');'
        );
        return $this;
    }

    /**
     * Drop an index if it exists
     * @param string $table_suffix
     * @param string $index_name
     * @return \psm\Util\Install\Installer
     */
    protected function dropIndexIfExists($table_suffix, $index_name)
    {
        if (!$this->ifIndexExists($table_suffix, $index_name)) {
            return $this;
        }
        if ($this->db->isMySQL()) {
            $this->execSQL(
                'DROP INDEX ' . $this->quoteIdentifier($index_name) .
                ' ON ' . $this->table($table_suffix) . ';'
            );
        } else {
            $this->execSQL('DROP INDEX ' . $this->quoteIdentifier($index_name) . ';');
        }
        return $this;
    }

    /**
     * Change the type of an existing column
     * @param string $table_suffix
     * @param string $column
     * @param string $postgres_type
     * @param string $mysql_definition
     * @return \psm\Util\Install\Installer
     */
    protected function alterColumn($table_suffix, $column, $postgres_type, $mysql_definition)
    {
        $sql = 'ALTER TABLE ' . $this->table($table_suffix) . ' ';
        if ($this->db->isPostgreSQL()) {
            $sql .= 'ALTER COLUMN ' . $this->quoteIdentifier($column) .
                ' TYPE ' . $postgres_type . ';';
        } else {
            $sql .= 'MODIFY COLUMN ' . $this->quoteIdentifier($column) .
                ' ' . $mysql_definition . ';';
        }
        $this->execSQL($sql);
        return $this;
    }

    /**
     * Change the default value of an existing column
     * @param string $table_suffix
     * @param string $column
     * @param string $postgres_default
     * @param string $mysql_definition
     * @return \psm\Util\Install\Installer
     */
    protected function setColumnDefault($table_suffix, $column, $postgres_default, $mysql_definition)
    {
        if ($this->db->isPostgreSQL()) {
            $this->execSQL(
                'ALTER TABLE ' . $this->table($table_suffix) .
                ' ALTER COLUMN ' . $this->quoteIdentifier($column) .
                ' SET DEFAULT ' . $postgres_default . ';'
            );
        } else {
            $this->execSQL(
                'ALTER TABLE ' . $this->table($table_suffix) .
                ' MODIFY COLUMN ' . $this->quoteIdentifier($column) .
                ' ' . $mysql_definition . ';'
            );
        }
        return $this;
    }

    /**
     * Insert rows ignoring duplicate key conflicts
     * @param string $table_suffix
     * @param array $columns
     * @param array $rows
     * @param array $conflict_columns columns for PostgreSQL ON CONFLICT target
     * @return \psm\Util\Install\Installer
     */
    protected function insertIgnore($table_suffix, array $columns, array $rows, array $conflict_columns = array())
    {
        $quoted_columns = array();
        foreach ($columns as $column) {
            $quoted_columns[] = $this->quoteIdentifier($column);
        }
        $values = array();
        foreach ($rows as $row) {
            $row_values = array();
            foreach ($row as $value) {
                $row_values[] = ($value === null) ? 'NULL' : $this->db->quote($value);
            }
            $values[] = '(' . implode(', ', $row_values) . ')';
        }
        $sql = ($this->db->isPostgreSQL() ? 'INSERT INTO ' : 'INSERT IGNORE INTO ') .
            $this->table($table_suffix) . ' (' . implode(', ', $quoted_columns) . ') VALUES ' .
            implode(', ', $values);
        if ($this->db->isPostgreSQL()) {
            if (!empty($conflict_columns)) {
                $quoted_conflict = array();
                foreach ($conflict_columns as $column) {
                    $quoted_conflict[] = $this->quoteIdentifier($column);
                }
                $sql .= ' ON CONFLICT (' . implode(', ', $quoted_conflict) . ') DO NOTHING';
            } else {
                $sql .= ' ON CONFLICT DO NOTHING';
            }
        }
        $this->execSQL($sql . ';');
        return $this;
    }

    /**
     * Retrieve table queries for install
     */
    public function install()
    {
        $this->installTables();

        $this->log('Populating database...');
        $key_col = $this->quoteIdentifier('key');
        $value_col = $this->quoteIdentifier('value');
        $queries = array();
        $queries[] = "INSERT INTO " . $this->table('servers') . " (
            ip, port, label, type, pattern, pattern_online, redirect_check,
            status, rtime, active, email, sms, pushover, webhook, telegram, jabber)
            VALUES ('http://sourceforge.net/index.php', 80, 'SourceForge', 'website', '',
                'yes', 'bad', 'on', '0.0000000', 'yes', 'yes', 'yes', 'yes', 'yes', 'yes', 'yes'),
                ('smtp.gmail.com', 465, 'Gmail SMTP', 'service', '',
                'yes', 'bad', 'on', '0.0000000', 'yes', 'yes', 'yes', 'yes', 'yes', 'yes', 'yes');";
        $queries[] = "INSERT INTO " . $this->table('users_servers') . " (user_id, server_id) VALUES (1, 1), (1, 2);";
        $queries[] = "INSERT INTO " . $this->table('config') . " ({$key_col}, {$value_col}) VALUES
                    ('language', 'en_US'),
                    ('proxy', '0'),
                    ('proxy_url', ''),
                    ('proxy_user', ''),
                    ('proxy_password', ''),
                    ('email_status', '1'),
                    ('email_add_url', '0'),
                    ('email_from_email', 'monitor@example.org'),
                    ('email_from_name', 'Server Monitor'),
                    ('email_smtp', ''),
                    ('email_smtp_host', ''),
                    ('email_smtp_port', ''),
                    ('email_smtp_security', ''),
                    ('email_smtp_username', ''),
                    ('email_smtp_password', ''),
                    ('sms_status', '0'),
                    ('sms_gateway', 'messagebird'),
                    ('sms_gateway_username', 'username'),
                    ('sms_gateway_password', 'password'),
                    ('sms_from', '1234567890'),
                    ('webhook_status', '0'),
                    ('pushover_status', '0'),
                    ('pushover_api_token', ''),
                    ('telegram_status', '0'),
                    ('telegram_add_url', '0'),
                    ('telegram_api_token', ''),
                    ('jabber_status', '1'),
                    ('jabber_host', ''),
                    ('jabber_port', ''),
                    ('jabber_username', ''),
                    ('jabber_domain', ''),
                    ('jabber_password', ''),
                    ('password_encrypt_key', '" . sha1(microtime()) . "'),
                    ('alert_type', 'status'),
                    ('log_status', '1'),
                    ('log_email', '1'),
                    ('log_sms', '1'),
                    ('log_pushover', '1'),
                    ('log_webhook', '1'),
                    ('log_telegram', '1'),
                    ('log_jabber', '1'),
                    ('discord_status', '0'),
                    ('log_jdiscord', '1'),
                    ('log_retention_period', '365'),
                    ('version', '" . PSM_VERSION . "'),
                    ('version_update_check', '" . PSM_VERSION . "'),
                    ('auto_refresh_servers', '0'),
                    ('show_update', '1'),
                    ('last_update_check', '0'),
                    ('cron_running', '0'),
                    ('cron_running_time', '0'),
                    ('cron_off_running', '0'),
                    ('cron_off_running_time', '0');";
        $this->execSQL($queries);
    }

    /**
     * Install the tables for the monitor
     */
    protected function installTables()
    {
        $tables = $this->getTableDefinitions();
        foreach ($tables as $name => $sql) {
            $suffix = substr($name, strlen(PSM_DB_PREFIX));
            $this->createTableIfNotExists($suffix);
        }
        $this->createIndexIfNotExists('servers_uptime', 'servers_uptime_server_id_idx', array('server_id'));
    }

    /**
     * Populate the tables and perform upgrades if necessary
     * @param string $version_from
     * @param string $version_to
     * @see isUpgradeRequired()
     */
    public function upgrade($version_from, $version_to)
    {
        if (version_compare($version_from, '2.1.0', '<')) {
            $this->upgrade210();
        }
        if (version_compare($version_from, '3.0.0', '<')) {
            $this->upgrade300();
        }
        if (version_compare($version_from, '3.1.0', '<')) {
            $this->upgrade310();
        }
        if (version_compare($version_from, '3.2.0', '<')) {
            $this->upgrade320();
        }
        if (version_compare($version_from, '3.2.1', '<')) {
            $this->upgrade321();
        }
        if (version_compare($version_from, '3.2.2', '<')) {
            $this->upgrade322();
        }
        if (version_compare($version_from, '3.3.0', '<')) {
            $this->upgrade330();
        }
        if (version_compare($version_from, '3.4.0', '<')) {
            $this->upgrade340();
        }
        if (version_compare($version_from, '3.4.2', '<')) {
            $this->upgrade342();
        }
        if (version_compare($version_from, '3.5.0', '<')) {
            $this->upgrade350();
        }
        if (version_compare($version_from, '3.6.0', '<')) {
            $this->upgrade360();
        }
        if (version_compare($version_from, '3.7.0', '<')) {
            $this->upgrade370();
        }
        psm_update_conf('version', $version_to);
    }

    /**
     * Upgrade for v2.1.0 release
     */
    protected function upgrade210()
    {
        $this->dropColumnIfExists('config', 'config_id');
        $this->ensurePrimaryKey('config', array('key'));
        $this->dropIndexIfExists('config', 'key');
        $this->dropIndexIfExists('config', PSM_DB_PREFIX . 'config_key_idx');

        $this->insertIgnore('config', array('key', 'value'), array(
            array('cron_running', '0'),
        ), array('key'));
        $this->insertIgnore('config', array('key', 'value'), array(
            array('cron_running_time', '0'),
        ), array('key'));

        $this->alterColumn('servers', 'error', 'varchar(255)', 'varchar(255) NULL');
        $this->alterColumn('servers', 'rtime', 'double precision', 'double NULL');
        $this->alterColumn('servers', 'last_online', 'timestamp', 'datetime NULL');
        $this->alterColumn('servers', 'last_check', 'timestamp', 'datetime NULL');
        $this->addColumnIfNotExists('servers', 'pattern', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('servers', 'last_offline', $this->timestampType() . ' NULL');
        $this->addColumnIfNotExists('servers', 'last_offline_duration', 'varchar(255) NULL');
    }

    /**
     * Upgrade for v3.0.0 release
     */
    protected function upgrade300()
    {
        $config = $this->table('config');
        $key_col = $this->quoteIdentifier('key');
        $value_col = $this->quoteIdentifier('value');
        $languages = array(
            'bg' => 'bg_BG',
            'de' => 'de_DE',
            'en' => 'en_US',
            'fr' => 'fr_FR',
            'kr' => 'ko_KR',
            'nl' => 'nl_NL',
            'br' => 'pt_BR',
        );
        foreach ($languages as $from => $to) {
            $this->execSQL(
                "UPDATE {$config} SET {$value_col}=" . $this->db->quote($to) .
                " WHERE {$key_col}='language' AND {$value_col}=" . $this->db->quote($from) . ";"
            );
        }

        $this->insertIgnore('config', array('key', 'value'), array(
            array('version_update_check', PSM_VERSION),
            array('email_smtp', ''),
            array('email_smtp_host', ''),
            array('email_smtp_port', ''),
            array('email_smtp_username', ''),
            array('email_smtp_password', ''),
        ), array('key'));

        $this->alterColumn('log', 'log_id', 'integer', 'int NOT NULL AUTO_INCREMENT');
        $this->alterColumn('log', 'server_id', 'integer', 'int NOT NULL');
        $this->alterColumn('servers', 'server_id', 'integer', 'int NOT NULL AUTO_INCREMENT');
        $this->addColumnIfNotExists('servers', 'warning_threshold', 'integer NOT NULL DEFAULT 1');
        $this->addColumnIfNotExists('servers', 'warning_threshold_counter', 'integer NOT NULL DEFAULT 0');
        $this->addColumnIfNotExists('servers', 'last_offline', $this->timestampType() . ' NULL');
        $this->addColumnIfNotExists('servers', 'last_offline_duration', 'varchar(255) NULL');

        $this->alterColumn('users', 'user_id', 'integer', 'int NOT NULL AUTO_INCREMENT');
        $this->addColumnIfNotExists('users', 'user_name', "varchar(64) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('users', 'password', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('users', 'password_reset_hash', 'varchar(64) DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'password_reset_timestamp', 'bigint DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'rememberme_token', 'varchar(64) DEFAULT NULL');
        $this->addColumnIfNotExists('users', 'level', 'smallint NOT NULL DEFAULT 20');
        // make sure all current users are admins (previously we didn't have non-admins):
        $this->execSQL("UPDATE " . $this->table('users') . " SET user_name=email, level=10;");
        $this->createIndexIfNotExists('users', 'unique_username', array('user_name'), true);

        $this->createTableIfNotExists('servers_uptime', false);
        $this->createTableIfNotExists('servers_history', false);
        $this->createTableIfNotExists('users_servers', false);

        // from 3.0 all user-server relations are in a separate table
        if ($this->ifColumnExists('users', 'server_id')) {
            $users = $this->db->select(PSM_DB_PREFIX . 'users', null, array('user_id', 'server_id'));
            if (!empty($users)) {
                foreach ($users as $user) {
                    $idc = array();
                    if ($user['server_id'] == '') {
                        continue;
                    }
                    if (strpos($user['server_id'], ',') === false) {
                        $idc[] = $user['server_id'];
                    } else {
                        $idc = explode(',', $user['server_id']);
                    }
                    foreach ($idc as $id) {
                        $this->db->save(PSM_DB_PREFIX . 'users_servers', array(
                            'user_id' => $user['user_id'],
                            'server_id' => $id,
                        ));
                    }
                }
            }
            $this->dropColumnIfExists('users', 'server_id');
        }
    }

    /**
     * Upgrade for v3.1.0 release
     */
    protected function upgrade310()
    {
        psm_update_conf('log_retention_period', '365');

        psm_update_conf('pushover_status', 0);
        psm_update_conf('log_pushover', 1);
        psm_update_conf('pushover_api_token', '');
        $this->addColumnIfNotExists('users', 'pushover_key', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('users', 'pushover_device', "varchar(255) NOT NULL DEFAULT ''");

        $this->addColumnIfNotExists('servers', 'pushover', "varchar(3) NOT NULL DEFAULT 'yes'");
        $this->alterColumn('log', 'type', 'varchar(50)', 'varchar(50) NOT NULL');

        $this->addColumnIfNotExists('servers', 'timeout', 'integer NULL DEFAULT NULL');
        $this->addColumnIfNotExists('servers', 'last_offline', $this->timestampType() . ' NULL');
        $this->addColumnIfNotExists('servers', 'last_offline_duration', 'varchar(255) NULL');

        $this->createTableIfNotExists('users_preferences', false);
    }

    /**
     * Upgrade for v3.2.0 release
     */
    protected function upgrade320()
    {
        psm_update_conf('password_encrypt_key', sha1(microtime()));
        $this->alterColumn('servers', 'ip', 'varchar(500)', 'varchar(500) NOT NULL');
        $this->addColumnIfNotExists('servers', 'website_username', 'varchar(255) NULL');
        $this->addColumnIfNotExists('servers', 'website_password', 'varchar(255) NULL');
        $this->insertIgnore('config', array('key', 'value'), array(
            array('proxy', '0'),
            array('proxy_url', ''),
            array('proxy_user', ''),
            array('proxy_password', ''),
        ), array('key'));

        // Create log_users table
        $this->createTableIfNotExists('log_users', false);

        // Migrate the data
        if ($this->ifColumnExists('log', 'user_id')) {
            $logs = $this->db->select(PSM_DB_PREFIX . 'log', null, array('log_id', 'user_id'));
            if (!empty($logs)) {
                foreach ($logs as $log) {
                    // Validation
                    if (empty($log['user_id']) || trim($log['user_id']) == '') {
                        continue;
                    }

                    // Insert into new table
                    foreach (explode(',', $log['user_id']) as $user_id) {
                        psm_add_log_user($log['log_id'], $user_id);
                    }
                }
            }

            // Drop old user_id('s) column
            $this->dropColumnIfExists('log', 'user_id');
        }
    }

    /**
     * Upgrade for v3.2.1 release
     */
    protected function upgrade321()
    {
        $this->addColumnIfNotExists('servers', 'header_name', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('servers', 'header_value', "varchar(255) NOT NULL DEFAULT ''");
    }

    /**
     * Upgrade for v3.2.2 release
     */
    protected function upgrade322()
    {
        $this->addColumnIfNotExists('users', 'telegram_id', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('servers', 'telegram', "varchar(3) NOT NULL DEFAULT 'yes'");
        $this->alterColumn('log', 'type', 'varchar(50)', 'varchar(50) NOT NULL');
        $this->insertIgnore('config', array('key', 'value'), array(
            array('telegram_status', '0'),
            array('log_telegram', '1'),
            array('telegram_api_token', ''),
        ), array('key'));
    }

    /**
     * Upgrade for v3.3.0 release
     */
    protected function upgrade330()
    {
        $this->addColumnIfNotExists('servers', 'last_offline', $this->timestampType() . ' NULL');
        $this->addColumnIfNotExists('servers', 'last_offline_duration', 'varchar(255) NULL');
        $this->addColumnIfNotExists('servers', 'pattern_online', "varchar(3) NOT NULL DEFAULT 'yes'");
        if (psm_get_conf('sms_gateway') == 'mollie') {
            psm_update_conf('sms_gateway', 'messagebird');
        }
    }

    /**
     * Upgrade for v3.4.0 release
     */
    protected function upgrade340()
    {
        /**
         * Redirect_check is first set to default ok.
         * If you have a lot of server that are redirecting,
         * this will make sure you're servers stay online.
         */
        $this->addColumnIfNotExists('servers', 'allow_http_status', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('servers', 'redirect_check', "varchar(3) NOT NULL DEFAULT 'ok'");
        $this->setColumnDefault('servers', 'redirect_check', "'bad'", "varchar(3) NOT NULL DEFAULT 'bad'");
        $this->addColumnIfNotExists('servers', 'last_error', 'varchar(255) NULL');
        $this->addColumnIfNotExists('servers', 'last_error_output', $this->nullableTextDefinition());
        $this->addColumnIfNotExists('servers', 'last_output', $this->nullableTextDefinition());
        $this->addColumnIfNotExists('servers', 'request_method', 'varchar(50) NULL');
        $this->addColumnIfNotExists('servers', 'post_field', 'varchar(255) NULL');
        $this->alterColumn('log', 'message', 'text', 'text NOT NULL');
        $this->insertIgnore('config', array('key', 'value'), array(
            array('combine_notifications', '1'),
        ), array('key'));
        $this->log('Combined notifications enabled. Check out the config page for more info.');
    }

    /**
     * Patch for v3.4.2 release
     * Version_compare was forgotten in v3.4.1 and query failed.
     * Fixed in v3.4.2, 3.4.1 has been removed.
     */
    protected function upgrade342()
    {
        $this->alterColumn('servers', 'last_output', 'text', 'text NULL');
    }

    /**
     * Upgrade for v3.5.0 release
     */
    protected function upgrade350()
    {
        $this->addColumnIfNotExists('servers', 'ssl_cert_expiry_days', 'integer NOT NULL DEFAULT 0');
        $this->addColumnIfNotExists('servers', 'ssl_cert_expired_time', 'varchar(255) NULL');

        if (
            @psm_password_decrypt(
                psm_get_conf('password_encrypt_key'),
                psm_get_conf('email_smtp_password')
            ) === false
        ) {
            // Prevents encrypting the password multiple times.
            $encrypted = psm_password_encrypt(
                psm_get_conf('password_encrypt_key'),
                psm_get_conf('email_smtp_password')
            );
            $this->execSQL(
                "UPDATE " . $this->table('config') . " SET " .
                $this->quoteIdentifier('value') . " = " . $this->db->quote($encrypted) .
                " WHERE " . $this->quoteIdentifier('key') . " = 'email_smtp_password';"
            );
            $this->log('SMTP password is now encrypted.');
        }

        $this->addColumnIfNotExists('users', 'jabber', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('servers', 'jabber', "varchar(3) NOT NULL DEFAULT 'yes'");
        $this->alterColumn('log', 'type', 'varchar(50)', 'varchar(50) NOT NULL');
        $this->insertIgnore('config', array('key', 'value'), array(
            array('jabber_status', '0'),
            array('log_jabber', '1'),
            array('jabber_host', ''),
            array('jabber_port', ''),
            array('jabber_username', ''),
            array('jabber_domain', ''),
            array('jabber_password', ''),
        ), array('key'));
    }

    /**
     * Patch for v3.6.0 release
     * Added support for Discord and webhooks
     * Password_reset_hash varchar 40 -> 64 to allow for SHA256 hash
     */
    protected function upgrade360()
    {
        $this->addColumnIfNotExists('users', 'webhook_url', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('users', 'webhook_json', "varchar(255) NOT NULL DEFAULT ''");
        $this->alterColumn('log', 'type', 'varchar(50)', 'varchar(50) NOT NULL');
        $this->addColumnIfNotExists('servers', 'webhook', "varchar(3) NOT NULL DEFAULT 'yes'");
        $this->addColumnIfNotExists('servers', 'custom_header', $this->nullableTextDefinition());
        $this->insertIgnore('config', array('key', 'value'), array(
            array('discord_status', '0'),
            array('log_discord', '1'),
            array('webhook_status', '0'),
            array('log_webhook', '1'),
        ), array('key'));
        $this->addColumnIfNotExists('users', 'discord', "varchar(255) NOT NULL DEFAULT ''");
        $this->addColumnIfNotExists('servers', 'discord', "varchar(3) NOT NULL DEFAULT 'yes'");
        $this->insertIgnore('users', array('user_name', 'level', 'name', 'email'), array(
            array('__PUBLIC__', 30, 'Public page', 'publicpage@psm.psm'),
        ), array('user_name'));
        $this->alterColumn('users', 'password_reset_hash', 'varchar(64)', 'varchar(64) DEFAULT NULL');
        $this->log('Public page is now available. Added user \'__PUBLIC__\'. See documentation for more info.');
    }

    /**
     * Upgrade for v3.7.0 release
     * Added check interval, slow response threshold and DNS monitoring options.
     */
    protected function upgrade370()
    {
        $this->addColumnIfNotExists('servers', 'check_interval', 'integer NOT NULL DEFAULT 1');
        $this->addColumnIfNotExists('servers', 'max_response_time', 'integer NOT NULL DEFAULT 0');
        $this->addColumnIfNotExists('servers', 'dns_record_type', "varchar(10) NOT NULL DEFAULT 'A'");
    }
}
