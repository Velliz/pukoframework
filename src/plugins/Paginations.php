<?php


namespace pukoframework\plugins;

use Exception;
use pukoframework\pda\DBI;

/**
 * Class Paginations
 * @package pukoframework\plugins
 *
 * @copyright DV 2016 - 2021
 * @author Didit Velliz diditvelliz@gmail.com
 */
class Paginations
{

    public $database = 'primary';

    public $query;

    public $http_verb = 'GET';

    private $response = [
        'page' => 0,
        'totalpage' => 0,
        'length' => 0,
        'displayed' => 0,
        'anchor' => [],
        'totaldata' => 0,
        'error' => 'No data'
    ];

    private $db_engine = 'mysql';

    private $page = 1;

    private $length = 10;

    private $order_column = '';

    private $sort = 'ASC';

    public function __construct($verb = 'GET')
    {
        $this->http_verb = $verb;

        //page length pointer
        //cast to int: PHP 8 throws a TypeError on arithmetic with non-numeric strings
        if (isset($_GET['page'])) {
            $this->page = (int)$_GET['page'];
        }
        if (isset($_GET['length'])) {
            $this->length = (int)$_GET['length'];
        }
    }

    public function SetDBEngine($engine = 'mysql')
    {
        $this->db_engine = $engine;
    }

    public function SetLength($length = 10)
    {
        $this->length = $length;
    }

    public function OrderBy($column, $sort) {
        $this->order_column = $column;
        $this->sort = $sort;
    }

    public function SetQuery($query, $database = 'primary')
    {
        $this->database = $database;

        $sql = "SELECT ";
        if ($this->db_engine === 'sqlsrv') {
            $sql = "SELECT TOP {$this->length} ";
        }
        $sql .= "*";
        $sql .= " FROM ({$query}) ";
        $sql .= "TEMP ";

        if (strlen($this->order_column) > 0) {
            if ($this->db_engine === 'mysql') {
                $sql .= "ORDER BY {$this->order_column} {$this->sort} ";
            }
        }

        $this->query = str_replace(';', '', $sql);
    }

    /**
     * @param callable|null $callbacks
     * @return array
     * @throws Exception
     */
    public function GetDataPaginations(?callable $callbacks = null)
    {
        if (empty($_GET)) {
            return $this->response;
        }

        $count_sql = "SELECT ";
        $count_sql .= "COUNT(*) results ";
        $count_sql .= "FROM ({$this->query}) counter ";
        $data = DBI::Prepare($count_sql, $this->database)->FirstRow();

        $total = intval($data['results']);

        //PHP 8 throws DivisionByZeroError instead of returning INF
        if ($this->length < 1) {
            $this->length = 10;
        }

        $begin = ($this->page > 1) ? ($this->page * $this->length) - $this->length : 0;
        $total_page = ceil($total / $this->length);
        $page_list = [];
        for ($i = 1; $i <= $total_page; $i++) {
            $page_list[] = [
                'page' => $i
            ];
        }

        $paginate_param = "";
        if ($this->db_engine === 'mysql') {
            $paginate_param .= " LIMIT {$begin},{$this->length}";
        }
        //workaround for sql server version 2012 or newer
        if ($this->db_engine === 'sqlsrv') {
            $paginate_param .= " OFFSET {$begin} ROWS FETCH NEXT {$this->length} ROWS ONLY";
        }

        $data = DBI::Prepare(($this->query . $paginate_param), $this->database)->GetData();

        $response = [
            'page' => (int)$this->page,
            'totalpage' => $total_page,
            'length' => $this->length,
            'displayed' => sizeof($data),
            'anchor' => $page_list,
            'totaldata' => $total,
            'data' => $data,
        ];

        if ($callbacks !== null) {
            $response['data'] = $callbacks($data);
        }

        return $response;
    }


}
