<?php
/**
 * Database compatibility helpers.
 *
 * mysqli_stmt_get_result() only exists when PHP uses the "mysqlnd" driver, and many shared hosts do not
 * have it (it once caused an HTTP 500 on the live server). These helpers read the rows of a prepared
 * statement with get_result when it is available and otherwise with bind_result, which works everywhere.
 * Always call them right after mysqli_stmt_execute().
 */

/** All rows of an executed prepared statement as an array of associative arrays. */
function dbFetchAll($stmt) {
    if (!defined('DB_FORCE_COMPAT') && function_exists('mysqli_stmt_get_result')) {
        $result = mysqli_stmt_get_result($stmt);
        $rows = [];
        while ($result && ($row = mysqli_fetch_assoc($result))) {
            $rows[] = $row;
        }
        return $rows;
    }
    $meta = mysqli_stmt_result_metadata($stmt);
    if (!$meta) {
        return [];
    }
    $current = [];
    $bind = [];
    while ($field = mysqli_fetch_field($meta)) {
        $current[$field->name] = null;
        $bind[] = &$current[$field->name];
    }
    mysqli_free_result($meta);
    mysqli_stmt_bind_result($stmt, ...$bind);
    $rows = [];
    while (mysqli_stmt_fetch($stmt)) {
        $copy = [];
        foreach ($current as $name => $value) {
            $copy[$name] = $value;   // copy: the bound variables are reused for the next row
        }
        $rows[] = $copy;
    }
    return $rows;
}

/** The first row of an executed prepared statement, or null when there is none. */
function dbFetchOne($stmt) {
    $rows = dbFetchAll($stmt);
    return $rows[0] ?? null;
}
