<?php
if (!function_exists('adminFilterSearch')) {
    function adminFilterSearch($id, $name, $value, $placeholder, $label = 'Search')
    {
        return '<div class="fb-search">'
            . '<label for="' . htmlspecialchars($id) . '" class="sr-only">' . htmlspecialchars($label) . '</label>'
            . '<svg class="fb-search-ico" viewBox="0 0 20 20" width="18" height="18" aria-hidden="true" focusable="false"><circle cx="8.5" cy="8.5" r="5.5" fill="none" stroke="currentColor" stroke-width="2"/><path d="M13 13l4.5 4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>'
            . '<input type="search" id="' . htmlspecialchars($id) . '" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars((string)$value) . '" placeholder="' . htmlspecialchars($placeholder) . '" maxlength="100" autocomplete="off">'
            . '</div>';
    }
}

if (!function_exists('adminFilterSelect')) {
    function adminFilterSelect($id, $name, $label, array $options, $selected, $allLabel, $wide = false)
    {
        $html = '<div class="fb-field' . ($wide ? ' fb-wide' : '') . '">'
            . '<label for="' . htmlspecialchars($id) . '">' . htmlspecialchars($label) . '</label>'
            . '<select id="' . htmlspecialchars($id) . '" name="' . htmlspecialchars($name) . '">'
            . '<option value="">' . htmlspecialchars($allLabel) . '</option>';
        foreach ($options as $optionValue => $optionLabel) {
            $html .= '<option value="' . htmlspecialchars((string)$optionValue) . '"' . ((string)$selected === (string)$optionValue ? ' selected' : '') . '>' . htmlspecialchars((string)$optionLabel) . '</option>';
        }
        return $html . '</select></div>';
    }
}

if (!function_exists('adminFilterDate')) {
    function adminFilterDate($id, $name, $label, $value)
    {
        return '<div class="fb-field fb-date">'
            . '<label for="' . htmlspecialchars($id) . '">' . htmlspecialchars($label) . '</label>'
            . '<input type="date" id="' . htmlspecialchars($id) . '" name="' . htmlspecialchars($name) . '" value="' . htmlspecialchars((string)$value) . '">'
            . '</div>';
    }
}

if (!function_exists('adminFilterActions')) {
    function adminFilterActions($resetHref, $filtersActive = false, $resetLabel = 'Reset')
    {
        $html = '<div class="fb-actions">';
        if ($filtersActive) {
            $html .= '<a href="' . htmlspecialchars($resetHref) . '" class="btn btn-secondary fb-btn">' . htmlspecialchars($resetLabel) . '</a>';
        }
        return $html . '</div>';
    }
}
