<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 0.9.1
 */

namespace pukoframework\pda;

use Exception;
use PDOException;
use PDOStatement;
use PDO;
use Throwable;
use pukoframework\config\Config;
use pukoframework\log\LogTransforms;

/**
 * Class DBI
 * @package pukoframework\pda
 *
 * Supported dbType values:
 *  - mysql
 *  - sqlsrv (driver: sqlsrv | odbc)
 *  - pgsql  (aliases: postgres, postgresql)
 *  - oci    (aliases: oracle) requires the pdo_oci extension
 */
class DBI
{

    use LogTransforms;

    /**
     * @var PDO|null
     */
    private static $dbi;

    /**
     * @var string|null name of the database config the open connection belongs to
     */
    private static $connectedDatabase = null;

    /**
     * @var int nesting level of the open transaction, 0 when none
     */
    private static $transactionDepth = 0;

    /**
     * @var bool set when a nested transaction was rolled back, so the outer one can not commit
     */
    private static $rollbackOnly = false;

    protected $query;

    protected $dbType;
    protected $dbName;
    private $username;
    private $password;
    private $host;
    private $port;

    private $driver = 'pdo';

    /**
     * @var bool emulated prepared statements, false means real server-side prepares (mysql only)
     */
    private $emulatePrepares = false;

    private $queryPattern = '#@([0-9]+)#';

    private static $defaultPorts = [
        'mysql' => '3306',
        'pgsql' => '5432',
        'sqlsrv' => '1433',
        'oci' => '1521',
    ];

    /**
     * @param $connection array
     * @param $database
     */
    protected function DBISet(array $connection, $database)
    {
        $dbConfig = isset($connection[$database]) ? $connection[$database] : [];

        $this->dbType = self::NormalizeDbType(isset($dbConfig['dbType']) ? $dbConfig['dbType'] : getenv('DB_TYPE'));
        $this->host = isset($dbConfig['host']) ? $dbConfig['host'] : getenv('DB_HOST');
        $this->port = isset($dbConfig['port']) ? $dbConfig['port'] : getenv('DB_PORT');

        $this->dbName = isset($dbConfig['dbName']) ? $dbConfig['dbName'] : getenv('DB_NAME');
        $this->username = isset($dbConfig['user']) ? $dbConfig['user'] : getenv('DB_USER');
        $this->password = isset($dbConfig['pass']) ? $dbConfig['pass'] : getenv('DB_PASS');

        if (isset($dbConfig['driver'])) {
            $this->driver = $dbConfig['driver'];
        } elseif (getenv('DB_DRIVER')) {
            $this->driver = getenv('DB_DRIVER');
        }

        if (isset($dbConfig['emulatePrepares'])) {
            $this->emulatePrepares = (bool)$dbConfig['emulatePrepares'];
        }

        if ($this->port === false || $this->port === null || $this->port === '') {
            $this->port = self::$defaultPorts[$this->dbType] ?? '';
        }
        if ($this->dbName === false || $this->dbName === null) {
            $this->dbName = '';
        }
    }

    /**
     * @param $dbType
     * @return string
     */
    private static function NormalizeDbType($dbType): string
    {
        $dbType = strtolower(trim((string)$dbType));
        switch ($dbType) {
            case 'postgres':
            case 'postgresql':
                return 'pgsql';
            case 'oracle':
                return 'oci';
            default:
                return $dbType;
        }
    }

    /**
     * @return string|null
     */
    protected function BuildDsn()
    {
        //connection from mysql
        if ($this->dbType === 'mysql') {
            if ($this->dbName !== '') {
                return "mysql:host=$this->host;port=$this->port;dbname=$this->dbName;charset=utf8mb4";
            }
            return "mysql:host=$this->host;port=$this->port;charset=utf8mb4";
        }
        if ($this->dbType === 'sqlsrv') {
            if ($this->driver === 'odbc') {
                //connection from pdo_odbc
                if ($this->dbName !== '') {
                    return "odbc:Driver={SQL Server};Server=$this->host;Database=$this->dbName";
                }
                return "odbc:Driver={SQL Server};Server=$this->host";
            }
            if ($this->driver === 'sqlsrv') {
                //connection from pdo_sqlsrv
                if ($this->dbName !== '') {
                    return "sqlsrv:Server=$this->host,$this->port;Database=$this->dbName";
                }
                return "sqlsrv:Server=$this->host,$this->port";
            }
        }
        //connection from pdo_pgsql
        if ($this->dbType === 'pgsql') {
            if ($this->dbName !== '') {
                return "pgsql:host=$this->host;port=$this->port;dbname=$this->dbName";
            }
            return "pgsql:host=$this->host;port=$this->port";
        }
        //connection from pdo_oci
        //dbName is the service name, e.g. ORCLPDB1 or XEPDB1.
        //leave host empty to use dbName as a TNS alias or a full connect descriptor.
        if ($this->dbType === 'oci') {
            if ($this->host === '' || $this->host === false || $this->host === null) {
                return "oci:dbname=$this->dbName;charset=AL32UTF8";
            }
            return "oci:dbname=//$this->host:$this->port/$this->dbName;charset=AL32UTF8";
        }
        return null;
    }

    /**
     * DBI constructor.
     * @param $query
     * @param $database
     * @throws Exception
     */
    protected function __construct($query, $database)
    {
        $this->query = $query;

        $this->DBISet(Config::Data('database'), $database);

        if (is_object(self::$dbi)) {
            if (self::$connectedDatabase === $database) {
                return;
            }
            if (self::HoldsConnection()) {
                $connected = self::$connectedDatabase;
                throw new Exception("Database error: can not use database '{$database}' while a transaction is open on '{$connected}'.");
            }
            self::$dbi = null;
            self::$connectedDatabase = null;
        }

        $pdoConnection = $this->BuildDsn();
        if ($pdoConnection === null) {
            throw new Exception("Database error: unsupported dbType '{$this->dbType}' with driver '{$this->driver}'.");
        }

        try {
            $opt = [
                PDO::ATTR_PERSISTENT => true,
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
            ];
            if ($this->dbType === 'mysql') {
                //real server-side prepares: values never become part of the sql text
                $opt[PDO::ATTR_EMULATE_PREPARES] = $this->emulatePrepares;
                //refuse stacked queries such as "1; DROP TABLE users"
                if (defined('PDO::MYSQL_ATTR_MULTI_STATEMENTS')) {
                    $opt[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = false;
                }
            }
            if ($this->dbType === 'oci') {
                //oracle returns upper case column names, normalize them like other databases
                $opt[PDO::ATTR_CASE] = PDO::CASE_LOWER;
            }
            self::$dbi = new PDO($pdoConnection, $this->username, $this->password, $opt);
            self::$connectedDatabase = $database;
        } catch (PDOException $ex) {
            self::$dbi = null;
            self::$connectedDatabase = null;

            $this->notify("Database error: {$ex->getMessage()}", $this->query, $ex->getTrace());
            throw new Exception("Database error: {$ex->getMessage()}");
        }
    }

    /**
     * @param $query string
     * @param null $database
     * @return DBI
     * @throws Exception
     */
    public static function Prepare(string $query = '', $database = null): DBI
    {
        if ($database === null) {
            $database = 'primary';
        }
        return new DBI($query, $database);
    }

    /**
     * Run a set of database operations inside one transaction.
     * Commits when the callback returns, rolls back and rethrows when it throws.
     * Nested calls join the outer transaction; if an inner one fails, the whole transaction is rolled back.
     *
     * DBI::Transaction(function () {
     *     $id = DBI::Prepare('orders')->Save([...], 'id');
     *     DBI::Prepare('stocks')->Update(['id' => 1], [...]);
     *     return $id;
     * });
     *
     * @param callable $callback
     * @param null $database
     * @return mixed the value returned by the callback
     * @throws Throwable
     */
    public static function Transaction(callable $callback, $database = null)
    {
        self::BeginTransaction($database);
        try {
            $result = $callback();
        } catch (Throwable $ex) {
            try {
                self::Rollback();
            } catch (Throwable $rollbackError) {
                //keep the original error, it explains why the transaction failed
            }
            throw $ex;
        }
        self::Commit();
        return $result;
    }

    /**
     * @param null $database
     * @throws Exception
     */
    public static function BeginTransaction($database = null)
    {
        if ($database === null) {
            $database = 'primary';
        }

        if (self::$transactionDepth > 0) {
            if (self::$connectedDatabase !== $database) {
                $connected = self::$connectedDatabase;
                throw new Exception("Database error: can not begin a transaction on '{$database}' while a transaction is open on '{$connected}'.");
            }
            self::$transactionDepth++;
            return;
        }

        $dbi = new DBI('BEGIN TRANSACTION', $database);
        try {
            self::$dbi->beginTransaction();
            self::$transactionDepth = 1;
            self::$rollbackOnly = false;
        } catch (PDOException $ex) {
            $dbi->Fail($ex);
        }
    }

    /**
     * @throws Exception
     */
    public static function Commit()
    {
        if (self::$transactionDepth === 0) {
            throw new Exception('Database error: there is no active transaction to commit.');
        }

        self::$transactionDepth--;
        if (self::$transactionDepth > 0) {
            return;
        }

        if (self::$rollbackOnly) {
            self::EndTransaction(false);
            throw new Exception('Database error: transaction rolled back because a nested transaction failed.');
        }
        self::EndTransaction(true);
    }

    /**
     * Roll back the open transaction. Does nothing when there is none.
     * @throws Exception
     */
    public static function Rollback()
    {
        if (self::$transactionDepth === 0) {
            return;
        }

        self::$transactionDepth--;
        if (self::$transactionDepth > 0) {
            //no savepoints: the outermost transaction will roll back everything
            self::$rollbackOnly = true;
            return;
        }
        self::EndTransaction(false);
    }

    /**
     * @return bool
     */
    public static function InTransaction(): bool
    {
        return self::$transactionDepth > 0;
    }

    /**
     * @param bool $commit
     * @throws Exception
     */
    private static function EndTransaction(bool $commit)
    {
        $pdo = self::$dbi;

        self::$transactionDepth = 0;
        self::$rollbackOnly = false;
        self::$dbi = null;
        self::$connectedDatabase = null;

        //DDL statements in mysql and oracle commit implicitly and end the transaction
        if ($pdo === null || !$pdo->inTransaction()) {
            return;
        }
        try {
            if ($commit) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
        } catch (PDOException $ex) {
            if ($commit) {
                try {
                    $pdo->rollBack();
                } catch (PDOException $ignored) {
                }
            }
            throw new Exception("Database error: {$ex->getMessage()}");
        }
    }

    /**
     * True while a transaction must keep the connection open: one from DBI::Transaction/BeginTransaction,
     * or one begun natively on the PDO object from DBI::GetPdo().
     * @return bool
     */
    private static function HoldsConnection(): bool
    {
        if (self::$transactionDepth > 0) {
            return true;
        }
        try {
            return self::$dbi instanceof PDO && self::$dbi->inTransaction();
        } catch (PDOException $ex) {
            return false;
        }
    }

    /**
     * Close the connection after a statement, unless a transaction keeps it open.
     */
    private function Release()
    {
        if (self::HoldsConnection()) {
            return;
        }
        self::$dbi = null;
        self::$connectedDatabase = null;
    }

    /**
     * @param PDOException $ex
     * @throws Exception
     */
    private function Fail(PDOException $ex)
    {
        $this->Release();

        $this->notify("Database error: {$ex->getMessage()}", $this->query, $ex->getTrace());
        throw new Exception("Database error: {$ex->getMessage()}");
    }

    /**
     * One identifier part: a plain name, or one already quoted with `...`, "..." or [...].
     */
    private const IDENTIFIER_PART = '(?:[\p{L}_][\p{L}\p{N}_$#]*|`[^`]+`|"[^"]+"|\[[^\]]+\])';

    /**
     * Validate a table, column or procedure name so it can be placed in sql text safely.
     * Accepts up to three dotted parts: column, table.column, schema.table.column / db.schema.table.
     * Plain names are wrapped in backticks for mysql when $tick is true.
     *
     * @param mixed $name
     * @param bool $tick
     * @return string
     * @throws Exception
     */
    private function Identifier($name, bool $tick = true): string
    {
        $name = trim((string)$name);
        $part = self::IDENTIFIER_PART;
        if (!preg_match("/^{$part}(?:\.{$part}){0,2}$/u", $name)) {
            $this->Release();
            throw new Exception("Database error: invalid identifier '{$name}'.");
        }
        if (!$tick || $this->dbType !== 'mysql') {
            return $name;
        }
        $parts = preg_split("/\.(?={$part}(?:\.|$))/u", $name);
        foreach ($parts as $i => $p) {
            if ($p[0] !== '`' && $p[0] !== '"' && $p[0] !== '[') {
                $parts[$i] = "`{$p}`";
            }
        }
        return implode('.', $parts);
    }

    /**
     * Bind the user parameters of GetData, FirstRow and Run with their real type.
     *
     * @param PDOStatement $statement
     * @param array $parameters
     */
    private function BindParameters(PDOStatement $statement, array $parameters)
    {
        $position = 1;
        foreach ($parameters as $key => $value) {
            if (is_int($key)) {
                $this->BindValue($statement, $position, $value);
                $position++;
            } else {
                $this->BindValue($statement, ':' . ltrim($key, ':'), $value);
            }
        }
    }

    /**
     * @param PDOStatement $statement
     * @param string|int $placeholder
     * @param mixed $value
     * @param bool $where
     * @throws Exception
     */
    private function BindValue(PDOStatement $statement, $placeholder, $value, bool $where = false)
    {
        if ($value === null) {
            $statement->bindValue($placeholder, null, PDO::PARAM_NULL);
            return;
        }
        if (is_bool($value)) {
            if ($this->dbType === 'pgsql') {
                if ($where) {
                    $statement->bindValue($placeholder, $value ? 1 : 0);
                } else {
                    $statement->bindValue($placeholder, $value ? 'true' : 'false', PDO::PARAM_STR);
                }
                return;
            }
            if ($this->dbType === 'oci') {
                //oracle has no boolean column type, false would be bound as an empty string (NULL)
                $statement->bindValue($placeholder, $value ? 1 : 0, PDO::PARAM_INT);
                return;
            }
            $statement->bindValue($placeholder, $value, PDO::PARAM_BOOL);
            return;
        }
        if (is_int($value)) {
            $statement->bindValue($placeholder, $value, PDO::PARAM_INT);
            return;
        }
        if (is_float($value)) {
            //no PARAM_FLOAT in PDO, keep full precision as a string
            $statement->bindValue($placeholder, $this->FloatString($value), PDO::PARAM_STR);
            return;
        }
        if (is_resource($value)) {
            $statement->bindValue($placeholder, $value, PDO::PARAM_LOB);
            return;
        }
        if (is_object($value) && !method_exists($value, '__toString')) {
            $this->Release();
            throw new Exception('Database error: can not bind a value of type ' . get_class($value) . '.');
        }
        if (is_array($value)) {
            $this->Release();
            throw new Exception('Database error: can not bind an array value.');
        }
        $statement->bindValue($placeholder, (string)$value, PDO::PARAM_STR);
    }

    /**
     * @param float $value
     * @return string
     */
    private function FloatString(float $value): string
    {
        $string = var_export($value, true);
        return strpos($string, 'E') === false && strpos($string, 'e') === false ? $string : sprintf('%.17F', $value);
    }

    /**
     * @param array $array
     * @param string $identity
     * @return bool|string
     * @throws Exception
     */
    public function Save(array $array = [], string $identity = '')
    {
        $table = $this->Identifier($this->query, false);
        if (strlen($identity) > 0) {
            $identity = $this->Identifier($identity, false);
        }

        //build key and value placeholders
        $keys = [];
        $placeholders = [];
        $values = [];
        $no = 0;
        foreach ($array as $k => $v) {
            $keys[] = $this->Identifier($k);
            $placeholders[] = ":v{$no}";
            $values[":v{$no}"] = $v;
            $no++;
        }
        $key_string = implode(', ', $keys);
        $value_string = implode(', ', $placeholders);

        //output inserted.? for sql-server
        $output = "";
        if ($this->dbType === 'sqlsrv' && strlen($identity) > 0) {
            $output = "OUTPUT INSERTED.{$identity}";
        }

        //returning ? for postgresql and oracle
        $returning = "";
        if ($this->dbType === 'pgsql' && strlen($identity) > 0) {
            $returning = " RETURNING {$identity}";
        }
        if ($this->dbType === 'oci' && strlen($identity) > 0) {
            $returning = " RETURNING {$identity} INTO :puko_last_id";
        }

        $last_id = null;
        $insert_text = "INSERT INTO {$table} ({$key_string}) {$output} VALUES ({$value_string}){$returning}";
        try {
            $statement = self::$dbi->prepare($insert_text);
            foreach ($values as $placeholder => $val) {
                $this->BindValue($statement, $placeholder, $val);
            }
            if ($this->dbType === 'oci' && strlen($identity) > 0) {
                $statement->bindParam(':puko_last_id', $last_id, PDO::PARAM_STR | PDO::PARAM_INPUT_OUTPUT, 255);
            }

            if ($statement->execute()) {
                if ($this->dbType === 'mysql') {
                    $last_id = self::$dbi->lastInsertId();
                }
                if (($this->dbType === 'pgsql' || $this->dbType === 'sqlsrv') && strlen($identity) > 0) {
                    $last_id = $statement->fetchColumn();
                }
                $this->Release();
                return $last_id;
            }
            $this->Release();
            return false;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return false;
    }

    /**
     * @param array $where
     * @return bool
     * @throws Exception
     */
    public function Delete(array $where = [])
    {
        if (count($where) === 0) {
            $this->Release();
            throw new Exception('Database error: Delete requires at least one where condition.');
        }
        $table = $this->Identifier($this->query, false);

        $conditions = [];
        $values = [];
        $no = 0;
        foreach ($where as $key => $value) {
            $conditions[] = $this->Identifier($key) . " = :w{$no}";
            $values[":w{$no}"] = $value;
            $no++;
        }
        $key_where = " WHERE " . implode(' AND ', $conditions);

        try {
            $statement = self::$dbi->prepare("DELETE FROM {$table}{$key_where}");
            foreach ($values as $placeholder => $val) {
                $this->BindValue($statement, $placeholder, $val, true);
            }
            $result = $statement->execute();

            $this->Release();

            return $result;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return false;
    }

    /**
     * @param array $ids
     * @param array $data
     * @return bool
     * @throws Exception
     */
    public function Update(array $ids = [], array $data = []): bool
    {
        if (count($ids) === 0) {
            $this->Release();
            throw new Exception('Database error: Update requires at least one where condition.');
        }
        if (count($data) === 0) {
            $this->Release();
            throw new Exception('Database error: Update requires at least one column to change.');
        }
        $table = $this->Identifier($this->query, false);

        $sets = [];
        $values = [];
        $no = 0;
        foreach ($data as $key => $val) {
            $sets[] = $this->Identifier($key) . " = :v{$no}";
            $values[":v{$no}"] = $val;
            $no++;
        }
        $key_string = implode(', ', $sets);

        $conditions = [];
        $where_values = [];
        $no = 0;
        foreach ($ids as $key => $val) {
            $conditions[] = $this->Identifier($key) . " = :w{$no}";
            $where_values[":w{$no}"] = $val;
            $no++;
        }
        $key_where = " WHERE " . implode(' AND ', $conditions);

        $update_text = "UPDATE {$table} SET {$key_string}{$key_where}";

        try {
            $statement = self::$dbi->prepare($update_text);
            foreach ($values as $placeholder => $val) {
                $this->BindValue($statement, $placeholder, $val);
            }
            foreach ($where_values as $placeholder => $val) {
                $this->BindValue($statement, $placeholder, $val, true);
            }
            $result = $statement->execute();

            $this->Release();

            return $result;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return false;
    }

    /**
     * @param array $parameters
     * @return array
     */
    private function FlattenParameters(array $parameters): array
    {
        if (isset($parameters[0]) && is_array($parameters[0])) {
            $flatern = [];
            foreach ($parameters[0] as $key => $item) {
                $flatern[$key] = $item;
            }
            $parameters = $flatern;
        }

        //@1, @2 ... become positional ? placeholders; named parameters use :name in the query
        if (count($parameters) > 0 && array_keys($parameters) === range(0, count($parameters) - 1)) {
            $this->query = preg_replace_callback($this->queryPattern, array($this, '_query_prepare_select'), $this->query);
        }
        return $parameters;
    }

    /**
     * @param array $parameters
     * @return PDOStatement
     */
    private function Execute(array $parameters): PDOStatement
    {
        $statement = self::$dbi->prepare($this->query);
        $this->BindParameters($statement, $parameters);
        $statement->execute();
        return $statement;
    }

    /**
     * @return array
     * @throws Exception
     */
    public function GetData(): array
    {
        $parameters = $this->FlattenParameters(func_get_args());
        try {
            $result = $this->Execute($parameters)->fetchAll(PDO::FETCH_ASSOC);

            $this->Release();

            return $result;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return [];
    }

    /**
     * @return mixed|null
     * @throws Exception
     */
    public function FirstRow()
    {
        $parameters = $this->FlattenParameters(func_get_args());
        try {
            $result = $this->Execute($parameters)->fetchAll(PDO::FETCH_ASSOC);
            $result = $result[0] ?? null;

            $this->Release();

            return $result;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return null;
    }

    /**
     * @return mixed|null
     * @throws Exception
     */
    public function Run()
    {
        $parameters = $this->FlattenParameters(func_get_args());
        try {
            $result = $this->Execute($parameters) !== null;
            $this->Release();

            return $result;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return null;
    }

    /**
     * @param string $sp_name
     * @param array $payloads
     * @return bool
     * @throws Exception
     */
    public function Call(string $sp_name = '', array $payloads = []): bool
    {
        $sp_name = $this->Identifier($sp_name, false);
        $payloads = array_values($payloads);
        $attr = implode(', ', array_fill(0, count($payloads), '?'));

        try {
            $statement = self::$dbi->prepare("CALL {$sp_name}({$attr})");
            $this->BindParameters($statement, $payloads);
            $result = $statement->execute();
            $this->Release();

            return $result;
        } catch (PDOException $ex) {
            $this->Fail($ex);
        }
        return false;
    }

    /**
     * @return string
     */
    private function _query_prepare_select(): string
    {
        return '?';
    }

    /**
     * Get the native PDO object to use directly in a project.
     * Opens the connection for $database (default 'primary') with the same configuration and
     * safety options as DBI, or returns the open one when it already belongs to that database.
     *
     * $pdo = DBI::GetPdo();
     * $statement = $pdo->prepare('SELECT * FROM users WHERE email = :email');
     * $statement->execute(['email' => $email]);
     *
     * A transaction begun natively ($pdo->beginTransaction()) is shared with DBI: DBI keeps
     * the connection open and runs its statements inside it until you commit or roll back.
     *
     * @param null $database
     * @return PDO
     * @throws Exception
     */
    public static function GetPdo($database = null): PDO
    {
        if ($database === null) {
            $database = 'primary';
        }
        new DBI('', $database);
        return self::$dbi;
    }

    /**
     * @param null $database
     * @return PDO
     * @throws Exception
     * @see DBI::GetPdo()
     */
    public static function _get_pdo_instance($database = null): PDO
    {
        return self::GetPdo($database);
    }

}
