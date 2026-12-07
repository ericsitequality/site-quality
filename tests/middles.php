<?php
// For made-up visits written straight into the tallies as counts per time group: gives every such visit the middle
// of its group as its seconds (the columns u0..u14), where a row has none yet. Real visits bring their own seconds.
function esq_test_fill_middles($wpdb, $table, $pre = '')
{
    $edges = array(5, 10, 15, 20, 30, 45, 60, 90, 120, 180, 300, 600, 1200, 1800, 3600);
    $set = array();
    $none = array();
    for ($i = 0; $i <= 14; $i++) {
        $low = $i === 0 ? 0 : $edges[$i - 1];
        $set[] = "{$pre}u{$i} = ({$pre}t{$i} * " . ($low + $edges[$i]) . ') DIV 2';
        $none[] = "{$pre}u{$i}";
    }
    $wpdb->query("UPDATE {$table} SET " . implode(', ', $set) . ' WHERE ' . implode(' + ', $none) . ' = 0');
}
