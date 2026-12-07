<?php
/**
 * A small stand-in for WordPress's database object, enough for the collector and the reports.
 * Used by the tests only. Talks to a scratch database on this computer.
 */

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

class Erics_Site_Quality_Test_DB
{
    public $prefix = 'wp_';
    public $options = 'wp_options';
    public $rows_affected = 0;
    public $last_error = '';
    /** The posts table, '' when a test has none (then every post is taken as real). */
    public $posts = '';
    public $queries = 0;
    private $link;

    public function __construct($database)
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $this->link = new mysqli('127.0.0.1', 'root', '', $database);
    }

    public function prepare($sql, ...$args)
    {
        $i = 0;
        return preg_replace_callback('/%[ds]/', function ($m) use (&$i, $args) {
            $value = $args[$i++];
            return $m[0] === '%d' ? (string) (int) $value : "'" . $this->link->real_escape_string((string) $value) . "'";
        }, $sql);
    }

    public function query($sql)
    {
        $this->queries++;
        $this->last_error = '';
        try {
            $result = $this->link->query($sql);
        } catch (mysqli_sql_exception $e) {
            // WordPress's own object reports a failed query as false and carries on.
            $this->last_error = $e->getMessage();
            return false;
        }
        $this->rows_affected = (int) $this->link->affected_rows;
        return $result;
    }

    public function get_var($sql)
    {
        $result = $this->query($sql);
        $row = $result ? $result->fetch_row() : null;
        return $row ? $row[0] : null;
    }

    public function get_results($sql, $output = null)
    {
        $result = $this->query($sql);
        return $result ? $result->fetch_all(MYSQLI_ASSOC) : array();
    }

    public function suppress_errors($on = true)
    {
        return false;
    }
}
