<?php
/**
 * pukoframework.
 * MVC PHP Framework for quick and fast PHP Application Development.
 * Copyright (c) 2016, Didit Velliz
 *
 * @author Didit Velliz
 * @link https://github.com/velliz/pukoframework
 * @since Version 1.5.0
 */

namespace pukoframework\plugins;

use Exception;

/**
 * Trait SqlPaging
 * @package pukoframework\plugins
 *
 * Builds the paging and ordering sql for Paginations and DataTables.
 * Engines: mysql, pgsql (postgres, postgresql), sqlsrv (2012 or newer), oci (oracle 12c or newer).
 */
trait SqlPaging
{

    /**
     * @param $engine
     * @return string
     */
    protected static function NormalizeEngine($engine): string
    {
        $engine = strtolower(trim((string)$engine));
        switch ($engine) {
            case 'postgres':
            case 'postgresql':
                return 'pgsql';
            case 'oracle':
                return 'oci';
            default:
                return $engine;
        }
    }

    /**
     * @param string $engine normalized engine name
     * @param int $offset rows to skip
     * @param int $length rows to return
     * @param bool $ordered whether the query already has an ORDER BY
     * @return string
     */
    protected static function PagingClause(string $engine, int $offset, int $length, bool $ordered): string
    {
        $offset = max(0, $offset);
        $length = max(0, $length);
        switch ($engine) {
            case 'mysql':
                return " LIMIT {$offset}, {$length}";
            case 'pgsql':
                return " LIMIT {$length} OFFSET {$offset}";
            case 'sqlsrv':
                //sql server only accepts OFFSET after an ORDER BY
                $order = $ordered ? '' : ' ORDER BY (SELECT NULL)';
                return "{$order} OFFSET {$offset} ROWS FETCH NEXT {$length} ROWS ONLY";
            case 'oci':
                return " OFFSET {$offset} ROWS FETCH NEXT {$length} ROWS ONLY";
            default:
                return '';
        }
    }

    /**
     * Build "a ASC, b DESC" from a column list that may carry its own directions,
     * e.g. "created_at DESC, id". Every column must be a plain or quoted identifier.
     *
     * @param string $columns
     * @param string $direction default direction, ASC or DESC
     * @return string
     * @throws Exception
     */
    protected static function OrderClause(string $columns, string $direction = 'ASC'): string
    {
        $direction = strtoupper(trim($direction));
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new Exception("Invalid sort direction '{$direction}', use ASC or DESC.");
        }

        $part = '(?:[\p{L}_][\p{L}\p{N}_$#]*|`[^`]+`|"[^"]+"|\[[^\]]+\])';
        $orders = [];
        foreach (explode(',', $columns) as $column) {
            $column = trim($column);
            if ($column === '') {
                continue;
            }
            if (!preg_match("/^({$part}(?:\\.{$part}){0,2})(?:\\s+(ASC|DESC))?$/iu", $column, $match)) {
                throw new Exception("Invalid order column '{$column}'.");
            }
            $dir = isset($match[2]) && $match[2] !== '' ? strtoupper($match[2]) : $direction;
            $orders[] = "{$match[1]} {$dir}";
        }
        return implode(', ', $orders);
    }

    /**
     * Read a column from a result row; oracle returns lower case keys.
     *
     * @param array $row
     * @param string $column
     * @return mixed|null
     */
    protected static function RowValue(array $row, string $column)
    {
        if (array_key_exists($column, $row)) {
            return $row[$column];
        }
        $lower = strtolower($column);
        if (array_key_exists($lower, $row)) {
            return $row[$lower];
        }
        foreach ($row as $key => $value) {
            if (strcasecmp((string)$key, $column) === 0) {
                return $value;
            }
        }
        return null;
    }

}
