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

    use SqlPaging;

    public $database = 'primary';

    public $query;

    private $raw_query = '';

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

    /**
     * @param string $engine mysql, pgsql (postgres), sqlsrv (2012 or newer) or oci (oracle 12c or newer)
     */
    public function SetDBEngine($engine = 'mysql')
    {
        $this->db_engine = self::NormalizeEngine($engine);
    }

    public function SetLength($length = 10)
    {
        $this->length = (int)$length;
    }

    /**
     * @param string $column one column or a list such as "created_at DESC, id"
     * @param string $sort ASC or DESC, used for columns without their own direction
     * @throws Exception
     */
    public function OrderBy($column, $sort = 'ASC')
    {
        //validated now so a bad value fails early; it is placed in the sql text
        self::OrderClause((string)$column, (string)$sort);
        $this->order_column = (string)$column;
        $this->sort = strtoupper(trim((string)$sort));
    }

    public function SetQuery($query, $database = 'primary')
    {
        $this->database = $database;
        $this->raw_query = str_replace(';', '', $query);
        $this->query = "SELECT * FROM ({$this->raw_query}) TEMP ";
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
        $count_sql .= "FROM ({$this->raw_query}) counter ";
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
        $ordered = strlen($this->order_column) > 0;
        if ($ordered) {
            $paginate_param .= "ORDER BY " . self::OrderClause($this->order_column, $this->sort);
        }
        $paginate_param .= self::PagingClause($this->db_engine, $begin, $this->length, $ordered);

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
