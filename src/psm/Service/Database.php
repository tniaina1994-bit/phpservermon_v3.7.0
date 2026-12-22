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
 **/

namespace psm\Service;

class Database
{

    /**
     * DB hostname
     * @var string $db_host
     */
    protected $db_host;

    /**
     * DB port
     * @var string|integer $db_port
     */
    protected $db_port;

    /**
     * DB name
     * @var string $db_name
     */
    protected $db_name;

    /**
     * DB user password
     * @var string $db_pass
     */
    protected $db_pass;

    /**
     * DB username
     * @var string $db_user
     */
    protected $db_user;

    /**
     * DB driver: pgsql or mysql (null when not connected/detected)
     * @var string|null $db_type
     */
    protected $db_type;

    /**
     * PDOStatement of last query
     * @var int|bool|\PDOStatement $last
     */
    protected $last;

    /**
     * PDO database connection identifier
     * @var \PDO $pdo
     * @see pdo()
     */
    protected $pdo;

    /**
     * Connect status
     * @var boolean
     * @see connect()
     */
    protected $status = false;

    /**
     * Cached primary key names per table
     * @var array $primary_keys
     */
    protected $primary_keys = array();

    /**
     * Constructor
     *
     * @param string $host
     * @param string $user
     * @param string $pass
     * @param string $db
     * @param string|integer $port
     * @param string|null $type pgsql, mysql, or empty/auto for auto-detection
     */
    public function __construct($host = null, $user = null, $pass = null, $db = null, $port = '', $type = null)
    {
        if ($host != null && $user != null && $pass !== null && $db != null) {
            $this->db_host = $host;
            $this->db_port = $port;
            $this->db_name = $db;
            $this->db_user = $user;
            $this->db_pass = $pass;
            $this->db_type = $this->normalizeDriver($type);
            $this->connect();
        }
    }

    /**
     * Normalize a driver name. Empty/auto values are resolved from PSM_DB_TYPE
     * or left null so the connection can auto-detect the driver.
     * @param string|null $driver
     * @return string|null
     */
    protected function normalizeDriver($driver)
    {
        if ($driver === null || trim((string) $driver) === '') {
            if (defined('PSM_DB_TYPE') && trim((string) PSM_DB_TYPE) !== '') {
                $driver = PSM_DB_TYPE;
            } else {
                return null;
            }
        }
        $driver = strtolower(trim((string) $driver));
        if (in_array($driver, array('pgsql', 'postgres', 'postgresql', 'pdo_pgsql'), true)) {
            return 'pgsql';
        }
        if (in_array($driver, array('mysql', 'mariadb', 'pdo_mysql'), true)) {
            return 'mysql';
        }
        if ($driver === 'auto') {
            return null;
        }
        return $driver;
    }

    /**
     * Exectues query and fetches result.
     *
     * If you dont want to fetch a result, use exec().
     * @param string $query SQL query
     * @param boolean $fetch automatically fetch results, or return PDOStatement?
     * @return \PDOStatement|int|bool|array object
     */
    public function query($query, $fetch = true)
    {
        // Execute query and process results
        try {
            $this->last = $this->pdo()->query($query);
        } catch (\PDOException $e) {
            $this->error($e);
        }

        if ($fetch && $this->last != false) {
            $cmd = strtolower(substr($query, 0, 6));

            switch ($cmd) {
                case 'insert':
                    // insert query, return insert id
                    $result = $this->getLastInsertedId();
                    break;
                case 'update':
                case 'delete':
                    // update/delete, returns rowCount
                    $result = $this->getNumRows();
                    break;
                default:
                    $result = $this->last->fetchAll(\PDO::FETCH_ASSOC);
                    break;
            }
        } else {
            $result = $this->last;
        }
        return $result;
    }

    /**
     * Execute SQL statement and return number of affected rows
     * @param string $query
     * @return int
     */
    public function exec($query)
    {
        try {
            $this->last = $this->pdo()->exec($query);
        } catch (\PDOException $e) {
            $this->error($e);
        }

        return $this->last;
    }

    /**
     * Prepare and execute SQL statement with parameters
     * @param string $query SQL statement
     * @param array $parameters An array of values with as many elements as there are
     *     bound parameters in the SQL statement
     * @param boolean $fetch automatically fetch results, or return PDOStatement?
     * @return array|\PDOStatement if $fetch = true, array, otherwise \PDOStatement
     */
    public function execute($query, $parameters, $fetch = true)
    {
        try {
            $this->last = $this->pdo()->prepare($query);
            $this->last->execute($parameters);
        } catch (\PDOException $e) {
            $this->error($e);
        }

        if ($fetch && $this->last != false) {
            $result = $this->last->fetchAll(\PDO::FETCH_ASSOC);
        } else {
            $result = $this->last;
        }
        return $result;
    }

    /**
     * Performs a select on the given table and returns an multi dimensional associative array with results
     * @param string $table tablename
     * @param mixed $where string or array with where data
     * @param array $fields array with fields to be retrieved. if empty all fields will be retrieved
     * @param string $limit limit. for example: 0,30
     * @param array $orderby fields for the orderby clause
     * @param string $direction ASC or DESC. Defaults to ASC
     * @return \PDOStatement array multi dimensional array with results
     */
    public function select($table, $where = null, $fields = null, $limit = '', $orderby = null, $direction = 'ASC')
    {
        // build query
        $query_parts = array();
        $query_parts[] = 'SELECT';

        // Fields
        if ($fields !== null && !empty($fields)) {
            $quoted_fields = array();
            foreach ($fields as $field) {
                $quoted_fields[] = $this->quoteIdentifier($field);
            }
            $query_parts[] = implode(',', $quoted_fields);
        } else {
            $query_parts[] = ' * ';
        }

        // From
        $query_parts[] = 'FROM ' . $this->quoteIdentifier($table);

        // Where clause
        $where_clause = $this->buildSQLClauseWhere($table, $where);
        if ($where_clause !== '') {
            $query_parts[] = $where_clause;
        }

        // Order by
        if ($orderby) {
            $order_clause = $this->buildSQLClauseOrderBy($orderby, $direction);
            if ($order_clause !== '') {
                $query_parts[] = $order_clause;
            }
        }

        // Limit
        if ($limit != '') {
            $query_parts[] = $this->buildSQLClauseLimit($limit);
        }

        $query = implode(' ', $query_parts);

        return $this->query($query);
    }

    /**
     * Alias to select() but uses limit = 1 to return only one row.
     * @param string $table tablename
     * @param mixed $where string or array with where data
     * @param array $fields array with fields to be retrieved. if empty all fields will be retrieved
     * @param array $orderby fields for the orderby clause
     * @param string $direction ASC or DESC. Defaults to ASC
     * @return array
     */
    public function selectRow($table, $where = null, $fields = null, $orderby = null, $direction = 'ASC')
    {
        $result = $this->select($table, $where, $fields, '1', $orderby, $direction);

        if (isset($result[0])) {
            $result = $result[0];
        }

        return $result;
    }

    /**
     * Remove a record from database
     * @param string $table tablename
     * @param mixed $where Where clause array or primary Id (string) or where clause (string)
     * @return int number of affected rows
     */
    public function delete($table, $where = null)
    {
        $sql = 'DELETE FROM ' . $this->quoteIdentifier($table) . ' ' .
            $this->buildSQLClauseWhere($table, $where);

        return $this->exec($sql);
    }

    /**
     * Insert or update data to the database
     * @param string $table table name
     * @param array $data data to save or insert
     * @param string|array $where either string ('user_id=2' or just '2' (works only with primary field)) or
     *  array with where clause (only when updating)
     * @return int|array|\PDOStatement
     */
    public function save($table, array $data, $where = null)
    {
        $table_name = $this->quoteIdentifier($table);

        if ($where === null) {
            // insert mode
            $fields = array();
            $values = array();
            foreach ($data as $field => $value) {
                $fields[] = $this->quoteIdentifier($field);
                $values[] = ($value === null) ? 'NULL' : $this->quote($value);
            }
            $query = "INSERT INTO {$table_name} (" . implode(', ', $fields) . ') ' .
                'VALUES (' . implode(', ', $values) . ')';

            return $this->query($query);
        }

        // update mode
        $set = array();
        foreach ($data as $field => $value) {
            $set[] = $this->quoteIdentifier($field) . ' = ' .
                (($value === null) ? 'NULL' : $this->quote($value));
        }
        $query = "UPDATE {$table_name} SET " . implode(', ', $set) . ' ' .
            $this->buildSQLClauseWhere($table, $where);

        return $this->exec($query);
    }

    /**
     * Insert multiple rows into a single table
     *
     * This method is preferred  over calling the insert() lots of times
     * so it can be optimized to be inserted with 1 query.
     * It can only be used if all inserts have the same fields, records
     * that do not match the fields provided in the first record will be
     * skipped.
     *
     * @param string $table
     * @param array $data
     * @return \PDOStatement
     * @see insert()
     */
    public function insertMultiple($table, array $data)
    {
        if (empty($data)) {
            return false;
        }

        $fields = array_keys($data[0]);

        // only keep rows that have all the fields of the first row
        $rows = array();
        foreach ($data as $row) {
            if (!empty(array_diff_key($fields, array_keys($row)))) {
                continue;
            }
            $rows[] = $row;
        }
        if (empty($rows)) {
            return false;
        }

        // prepare first part
        $quoted_fields = array();
        foreach ($fields as $field) {
            $quoted_fields[] = $this->quoteIdentifier($field);
        }
        $query = 'INSERT INTO ' . $this->quoteIdentifier($table) . ' (' .
            implode(',', $quoted_fields) . ') VALUES ';

        // prepare all rows to be inserted with placeholders for vars
        $q_part = array_fill(0, count($fields), '?');
        $q_part = '(' . implode(',', $q_part) . ')';
        $query .= implode(',', array_fill(0, count($rows), $q_part));

        $pst = $this->pdo()->prepare($query);

        $parameters = array();
        foreach ($rows as $row) {
            foreach ($fields as $field) {
                $parameters[] = $row[$field];
            }
        }

        try {
            $this->last = $pst->execute($parameters);
        } catch (\PDOException $e) {
            $this->error($e);
        }
        return $this->last;
    }

    /**
     * Check if a certain table exists.
     * @param string $table
     * @return boolean
     */
    public function ifTableExists($table)
    {
        $schema = $this->isMySQL() ? 'DATABASE()' : 'current_schema()';
        $if_exists = $this->query(
            "SELECT COUNT(*) AS cnt
            FROM information_schema.tables
            WHERE table_schema = {$schema}
            AND table_name = " . $this->quote($table)
        );

        return isset($if_exists[0]['cnt']) && (int) $if_exists[0]['cnt'] > 0;
    }

    /**
     * Quote a database identifier (table or column name)
     * @param string $identifier
     * @return string
     */
    public function quoteIdentifier($identifier)
    {
        if ($this->isMySQL()) {
            return '`' . str_replace('`', '``', $identifier) . '`';
        }
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * Quote a string
     * @param string $value
     * @return string
     */
    public function quote($value)
    {
        return $this->pdo()->quote($value);
    }

    /**
     * Get the PDO object
     * @return \PDO
     */
    public function pdo()
    {
        return $this->pdo;
    }

    /**
     * Get number of rows of last statement
     * @return int number of rows
     */
    public function getNumRows()
    {
        return $this->last->rowCount();
    }

    /**
     * Get the last inserted id after an insert
     * @return int
     */
    public function getLastInsertedId()
    {
        try {
            return $this->pdo()->lastInsertId();
        } catch (\PDOException $e) {
            // PostgreSQL throws when no sequence has been used yet in this session
            return 0;
        }
    }

    /**
     * Get the primary key field of a table
     * @param string $table
     * @return string|null
     */
    public function getPrimary($table)
    {
        if (!array_key_exists($table, $this->primary_keys)) {
            if ($this->isMySQL()) {
                $result = $this->query(
                    "SELECT COLUMN_NAME AS column_name
                    FROM information_schema.KEY_COLUMN_USAGE
                    WHERE TABLE_SCHEMA = DATABASE()
                        AND TABLE_NAME = " . $this->quote($table) . "
                        AND CONSTRAINT_NAME = 'PRIMARY'
                    ORDER BY ORDINAL_POSITION
                    LIMIT 1"
                );
            } else {
                $result = $this->query(
                    "SELECT kcu.column_name
                    FROM information_schema.table_constraints tc
                    JOIN information_schema.key_column_usage kcu
                        ON tc.constraint_name = kcu.constraint_name
                        AND tc.table_schema = kcu.table_schema
                    WHERE tc.constraint_type = 'PRIMARY KEY'
                        AND tc.table_schema = current_schema()
                        AND tc.table_name = " . $this->quote($table) . "
                    ORDER BY kcu.ordinal_position
                    LIMIT 1"
                );
            }
            if (!empty($result[0])) {
                $row = array_change_key_case($result[0], CASE_LOWER);
                $this->primary_keys[$table] = isset($row['column_name']) ? $row['column_name'] : null;
            } else {
                $this->primary_keys[$table] = null;
            }
        }
        return $this->primary_keys[$table];
    }

    /**
     * Build WHERE clause for query
     * @param string $table table name
     * @param mixed $where can be primary id (eg '2'), can be string (eg 'name=pepe') or can be array
     * @return string sql where clause
     * @see buildSQLClauseOrderBy()
     */
    public function buildSQLClauseWhere($table, $where = null)
    {

        $query = '';

        if ($where !== null) {
            if (is_array($where)) {
                $query .= " WHERE ";

                foreach ($where as $field => $value) {
                    if ($value === null) {
                        $query .= $this->quoteIdentifier($field) . ' IS NULL AND ';
                    } else {
                        $query .= $this->quoteIdentifier($field) . '=' . $this->quote($value) . ' AND ';
                    }
                }
                $query = substr($query, 0, -5);
            } else {
                if (strpos($where, '=') === false) {
                    // no field given, use primary field
                    $primary = $this->getPrimary($table);
                    $query .= ' WHERE ' . $this->quoteIdentifier($primary) .
                        '=' . $this->quote($where);
                } elseif (strpos(strtolower(trim($where)), 'where') === false) {
                    $query .= " WHERE {$where}";
                } else {
                    $query .= ' ' . $where;
                }
            }
        }
        return $query;
    }

    /**
     * Build LIMIT clause for a query, supporting the legacy "offset,count" format
     * @param string $limit
     * @return string sql limit clause
     */
    protected function buildSQLClauseLimit($limit)
    {
        $limit = trim((string) $limit);
        if (preg_match('/^(\d+)\s*,\s*(\d+)$/', $limit, $matches)) {
            return 'LIMIT ' . $matches[2] . ' OFFSET ' . $matches[1];
        }
        if (stripos($limit, 'limit') === 0) {
            return $limit;
        }
        return 'LIMIT ' . $limit;
    }

    /**
     * Build ORDER BY clause for a query
     * @param mixed $order_by can be string (with or without order by) or array
     * @param string $direction
     * @return string sql order by clause
     * @see buildSQLClauseWhere()
     */
    public function buildSQLClauseOrderBy($order_by, $direction)
    {
        $query = '';

        if ($order_by !== null) {
            if (is_array($order_by)) {
                $query .= " ORDER BY ";

                foreach ($order_by as $field) {
                    $query .= $this->quoteIdentifier($field) . ", ";
                }
                // remove trailing ", "
                $query = substr($query, 0, -2);
            } else {
                if (strpos(strtolower(trim($order_by)), 'order by') === false) {
                    $query .= " ORDER BY {$order_by}";
                } else {
                    $query .= ' ' . $order_by;
                }
            }
        }
        if (strlen($query) > 0) {
            // check if "ASC" or "DESC" is already in the order by clause
            if (
                strpos(strtolower(trim($query)), 'asc') === false &&
                strpos(strtolower(trim($query)), 'desc') === false
            ) {
                $query .= ' ' . $direction;
            }
        }

        return $query;
    }

    /**
     * Get the host of the current connection
     * @return string
     */
    public function getDbHost()
    {
        return $this->db_host;
    }

    /**
     * Get the db name of the current connection
     * @return string
     */
    public function getDbName()
    {
        return $this->db_name;
    }

    /**
     * Get the db user of the current connection
     * @return string
     */
    public function getDbUser()
    {
        return $this->db_user;
    }

    /**
     * Get status of the connection
     * @return boolean
     */
    public function status()
    {
        return $this->status;
    }

    /**
     * Get the database driver name
     * @return string|null pgsql or mysql, null when unknown
     */
    public function getDriver()
    {
        return $this->db_type;
    }

    /**
     * Get a human readable database driver label
     * @return string
     */
    public function getDriverLabel()
    {
        if ($this->db_type === 'pgsql') {
            return 'PostgreSQL';
        }
        if ($this->db_type === 'mysql') {
            return 'MySQL/MariaDB';
        }
        return 'Database';
    }

    /**
     * Check if the current connection uses PostgreSQL
     * @return boolean
     */
    public function isPostgreSQL()
    {
        return $this->db_type === 'pgsql';
    }

    /**
     * Check if the current connection uses MySQL/MariaDB
     * @return boolean
     */
    public function isMySQL()
    {
        return $this->db_type === 'mysql';
    }

    /**
     * Connect to the database.
     *
     * @return \PDO|false
     */
    protected function connect()
    {
        $drivers = $this->getDriverCandidates();

        if (empty($drivers)) {
            $this->status = false;
            trigger_error(
                'No supported PDO database driver is available (pdo_pgsql or pdo_mysql).',
                E_USER_WARNING
            );
            return false;
        }

        $last_exception = null;

        foreach ($drivers as $driver) {
            if (!in_array($driver, array('pgsql', 'mysql'), true)) {
                $last_exception = new \PDOException('Unsupported database driver: ' . $driver);
                $this->db_type = $driver;
                continue;
            }

            try {
                $dsn = $this->buildDSN($driver);
                $this->pdo = new \PDO($dsn, $this->db_user, $this->db_pass);
                $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                $this->initializeConnection($driver);
                $this->db_type = $driver;
                $this->status = true;
                return $this->pdo;
            } catch (\PDOException $e) {
                $last_exception = $e;
                $this->pdo = null;
                if (count($drivers) === 1) {
                    $this->db_type = $driver;
                }
            }
        }

        $this->status = false;
        return $this->onConnectFailure($last_exception);
    }

    /**
     * Get the ordered list of drivers to try.
     * @return array
     */
    protected function getDriverCandidates()
    {
        if ($this->db_type !== null) {
            return array($this->db_type);
        }

        $available = \PDO::getAvailableDrivers();
        $host = strtolower((string) $this->db_host);
        $port = trim((string) $this->db_port);

        if (strpos($host, 'mysql') !== false || strpos($host, 'maria') !== false) {
            $order = array('mysql', 'pgsql');
        } elseif (strpos($host, 'postgres') !== false || strpos($host, 'pgsql') !== false) {
            $order = array('pgsql', 'mysql');
        } elseif ($port === '5432' || (ctype_digit($port) && (int) $port > 3306)) {
            $order = array('pgsql', 'mysql');
        } else {
            // default to legacy MySQL first; fall back to PostgreSQL
            $order = array('mysql', 'pgsql');
        }

        $candidates = array();
        foreach ($order as $driver) {
            if (in_array($driver, $available, true)) {
                $candidates[] = $driver;
            }
        }
        return $candidates;
    }

    /**
     * Build the PDO DSN for a driver
     * @param string $driver
     * @return string
     */
    protected function buildDSN($driver)
    {
        $isHostUnixSocket = strpos((string) $this->db_host, ':') === 0 ||
            strpos((string) $this->db_host, '/') === 0;

        if ($driver === 'mysql') {
            if ($isHostUnixSocket) {
                $dsn = 'mysql:unix_socket=' . ltrim($this->db_host, ':') .
                    ';dbname=' . $this->db_name .
                    ';charset=utf8mb4';
            } else {
                $dsn = 'mysql:host=' . $this->db_host .
                    ';dbname=' . $this->db_name .
                    ';charset=utf8mb4';
                if (!empty($this->db_port)) {
                    $dsn .= ';port=' . $this->db_port;
                }
            }
            return $dsn;
        }

        if ($isHostUnixSocket) {
            $dsn = 'pgsql:host=' . ltrim($this->db_host, ':') .
                ';dbname=' . $this->db_name;
            if (!empty($this->db_port)) {
                $dsn .= ';port=' . $this->db_port;
            }
        } else {
            $dsn = 'pgsql:host=' . $this->db_host .
                ';dbname=' . $this->db_name;
            if (!empty($this->db_port)) {
                $dsn .= ';port=' . $this->db_port;
            }
        }
        return $dsn;
    }

    /**
     * Apply driver specific session settings
     * @param string $driver
     */
    protected function initializeConnection($driver)
    {
        if ($driver === 'pgsql') {
            $this->pdo->exec("SET client_encoding TO 'UTF8'");
            $this->pdo->exec("SET TIME ZONE " . $this->pdo->quote(date_default_timezone_get()));
        } elseif ($driver === 'mysql') {
            $this->pdo->exec('SET NAMES utf8mb4');
            $this->pdo->exec("SET time_zone = " . $this->pdo->quote(date('P')));
        }
    }

    /**
     * Is called after connection failure
     * @param \PDOException|null $e
     */
    protected function onConnectFailure(?\PDOException $e = null)
    {
        $message = $e instanceof \PDOException ? $e->getMessage() : 'unknown error';
        trigger_error($this->getDriverLabel() . ' connection failed: ' . $message, E_USER_WARNING);
        return false;
    }

    /**
     * Disconnect from current link
     */
    protected function disconnect()
    {
        $this->pdo = null;
    }

    /**
     * Handle a PDOException
     * @param \PDOException $e
     */
    protected function error(\PDOException $e)
    {
        trigger_error('SQL error: ' . $e->getMessage(), E_USER_WARNING);
    }
}
