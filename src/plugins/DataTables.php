<?php

namespace pukoframework\plugins;

use Exception;
use pukoframework\pda\DBI;
use pukoframework\Request;

/**
 * Class DataTables.
 * @package pukoframework\plugins
 *
 * @copyright DV 2016 - 2019
 * @author Didit Velliz diditvelliz@gmail.com
 */
class DataTables
{

    use SqlPaging;

    const GET = 'GET';
    const POST = 'POST';
    const JSON_POST = 'JSON_POST';

    /**
     * @var string database
     */
    public $database = 'primary';

    /**
     * @var string
     * sql query
     */
    public $query;

    public $raw_query;

    /**
     * @var int
     */
    public $total_columns;

    /**
     * @var array
     */
    private $column_names = [];

    public $http_verb = 'POST';

    private $draw = 1;

    private $order_index = 0;
    private $order_dir = 'asc';

    private $start = 0;
    private $length = 0;

    private $search_terms = null;

    private $search_array = [];

    private $records_total = 0;
    private $records_filtered = 0;

    private $response = [
        'draw' => 1,
        'recordsTotal' => 0,
        'recordsFiltered' => 0,
        'error' => 'No data',
    ];

    private $db_engine = 'mysql';

    /**
     * DataTables constructor.
     * @param string $verb
     * @internal param string $query
     */
    public function __construct($verb = 'POST')
    {
        //draw pointer
        $this->draw = Request::Post('draw', 0);

        //order pointer
        //only a column number and asc/desc are accepted, they are placed in the sql text
        $this->order_index = null;
        if (isset($_POST['order'][0]['column']) && is_numeric($_POST['order'][0]['column'])) {
            $this->order_index = (int)$_POST['order'][0]['column'];
        }
        $this->order_dir = null;
        if (isset($_POST['order'][0]['dir']) && is_string($_POST['order'][0]['dir'])) {
            $dir = strtolower(trim($_POST['order'][0]['dir']));
            $this->order_dir = in_array($dir, ['asc', 'desc'], true) ? $dir : null;
        }

        //page length pointer
        //cast to int: PHP 8 throws a TypeError on arithmetic with non-numeric strings
        $this->start = isset($_POST['start']) ? (int)$_POST['start'] : 0;
        $this->length = isset($_POST['length']) ? (int)$_POST['length'] : 0;

        //search terms
        if (!empty($_POST['search']['value']) && is_string($_POST['search']['value'])) {
            $this->search_terms = $_POST['search']['value'];
        }

        // post, put, get etc...
        $this->http_verb = $verb;
    }

    /**
     * @param string $engine mysql, pgsql (postgres), sqlsrv (2012 or newer), sqlsrv2000 or oci (oracle 12c or newer)
     */
    public function SetDBEngine($engine = 'mysql')
    {
        $this->db_engine = self::NormalizeEngine($engine);
    }

    /**
     * @param $selected_columns
     * @throws Exception
     */
    public function SetColumnSpec($selected_columns)
    {
        $total = count($selected_columns);
        if ($total === 0) {
            throw new Exception('You must provide column to displayed!');
        }
        for ($i = 0; $i < $total; $i++) {
            $this->column_names[] = $selected_columns[$i];
        }
        $this->total_columns = $total;
    }

    /**
     * @param $query
     * @param string $database
     */
    public function SetQuery($query, $database = 'primary')
    {
        $this->database = $database;

        $this->raw_query = str_replace(';', '', $query);

        $sql = "SELECT ";
        $sql .= "*";
        $sql .= " FROM ({$query}) ";
        $sql .= "TEMP ";
        $this->query = str_replace(';', '', $sql);
    }

    /**
     * @param string $dir
     * @return void
     * @desc ignore default datatables sorting index and implement this configuration instead.
     */
    public function OverrideOrderDir(string $dir = 'asc')
    {
        $dir = strtolower(trim($dir));
        $this->order_dir = in_array($dir, ['asc', 'desc'], true) ? $dir : 'asc';
    }

    /**
     * @param int $index
     * @return void
     * @desc ignore default datatables sorting column position and implement this configuration instead.
     */
    public function OverrideOrderIndex(int $index = 0)
    {
        $this->order_index = $index;
    }

    /**
     * @param callable|null $callback
     * @return array DataTables get ajax requests
     * DataTables POST ajax requests
     * @throws Exception
     */
    public function GetDataTables(?callable $callback = null)
    {
        if (empty($_POST)) {
            return $this->response;
        }

        $raw_for_count = $this->raw_query;
        if ($this->db_engine === 'pgsql') {
            $raw_for_count = preg_replace('/\s+ORDER\s+BY\s+[\s\S]+$/i', '', $this->raw_query);
        }
        $count_sql = "SELECT ";
        $count_sql .= "COUNT(*) results ";
        $count_sql .= "FROM ({$raw_for_count}) counter ";
        $data = DBI::Prepare($count_sql, $this->database)->FirstRow();
        $this->records_total = intval(self::RowValue($data ?? [], 'results'));
        $this->records_filtered = $this->records_total;

        //search terms are bound as parameters, never placed in the sql text
        $search_values = [];
        if ($this->search_terms !== null) {
            for ($i = 0; $i < count($this->column_names); $i++) {
                $placeholder = "dt_search_{$i}";
                $search_values[$placeholder] = "%{$this->search_terms}%";
                if ($this->db_engine === 'pgsql') {
                    $this->search_array[] = "CAST({$this->column_names[$i]} AS TEXT) ILIKE :{$placeholder}";
                } elseif ($this->db_engine === 'oci') {
                    //oracle LIKE is case sensitive and needs text for number and date columns
                    $this->search_array[] = "LOWER(TO_CHAR({$this->column_names[$i]})) LIKE LOWER(:{$placeholder})";
                } else {
                    $this->search_array[] = "{$this->column_names[$i]} LIKE :{$placeholder}";
                }
            }
        }

        $search_param = "";
        if (count($this->search_array) > 0) {
            $likes = implode(" OR ", $this->search_array);
            $search_param .= " WHERE {$likes} ";

            $filtered = DBI::Prepare(
                "SELECT COUNT(*) results FROM ({$this->query}{$search_param}) filtered",
                $this->database
            )->FirstRow($search_values);

            $this->records_filtered = intval(self::RowValue($filtered ?? [], 'results'));

            //workaround for sql server version 2000 until 2010
            //raw query must contains: "ROW_NUMBER() OVER (ORDER BY ?) AS RowNumber"
            if ($this->db_engine === 'sqlsrv2000') {
                $cap = $this->length + $this->start;
                $search_param .= " AND RowNumber BETWEEN {$this->start} AND {$cap} ";
            }
        } else {
            //workaround for sql server version 2000 until 2010
            //raw query must contains: "ROW_NUMBER() OVER (ORDER BY ?) AS RowNumber"
            if ($this->db_engine === 'sqlsrv2000') {
                $cap = $this->length + $this->start;
                $search_param .= " WHERE RowNumber BETWEEN {$this->start} AND {$cap} ";
            }
        }

        $ordered = false;
        if ($this->order_index !== null && $this->order_dir !== null && isset($this->column_names[$this->order_index])) {
            $sort_order_dir = strtoupper($this->order_dir);
            $search_param .= " ORDER BY {$this->column_names[$this->order_index]} {$sort_order_dir}";
            $ordered = true;
        }
        //datatables sends length -1 for "show all"
        if ($this->length >= 0) {
            $search_param .= self::PagingClause($this->db_engine, $this->start, $this->length, $ordered);
        }

        $data = DBI::Prepare(
            ($this->query . $search_param),
            $this->database
        )->GetData($search_values);

        if ($callback !== null) {
            $data = $callback($data);
        }

        $response = [
            'draw' => intval($this->draw),
            'recordsTotal' => $this->records_total,
            'recordsFiltered' => $this->records_filtered,
            'recordsDisplayed' => count($data),
            'data' => [],
        ];

        //make the visible column is only from column specs
        foreach ($data as $a_row) {
            $row = [];
            for ($i = 0; $i < $this->total_columns; $i++) {
                $row[] = self::RowValue($a_row, $this->column_names[$i]);
            }
            $response['data'][] = $row;
        }

        return $response;
    }
}
