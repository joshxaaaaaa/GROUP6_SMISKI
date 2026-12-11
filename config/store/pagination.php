<?php

function renderPagination($page, $totalPages, array $params, $script) {
    if ($totalPages <= 1) {
        return '';
    }
    $link = function ($p, $label, $disabled = false, $current = false) use ($params, $script) {
        if ($current) {
            return '<span aria-current="page" class="pager-link is-current">' . $label . '</span>';
        }
        if ($disabled) {
            return '<span class="pager-link is-disabled">' . $label . '</span>';
        }
        $query = http_build_query(array_merge($params, ['page' => $p]));
        return '<a class="pager-link" href="' . htmlspecialchars($script . '?' . $query, ENT_QUOTES, 'UTF-8') . '">' . $label . '</a>';
    };
    $html = '<nav aria-label="Pagination" class="pager">';
    $html .= $link($page - 1, '&laquo; Prev', $page <= 1);
    $start = max(1, $page - 2);
    $end = min($totalPages, $page + 2);
    for ($p = $start; $p <= $end; $p++) {
        $html .= $link($p, (string)$p, false, $p === $page);
    }
    $html .= $link($page + 1, 'Next &raquo;', $page >= $totalPages);
    return $html . '</nav>';
}

function validDateOrNull($value) {
    if (!is_string($value)) {
        return false;
    }
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$dt || $dt->format('Y-m-d') !== $value) {
        return false;
    }
    return $value;
}

function todayDate() {
    try {
        return (string)getDB()->query("SELECT CURDATE()")->fetchColumn();
    } catch (Exception $e) {
        return date('Y-m-d');
    }
}
