<?php
/**
 * Philippine address (Region → Province → City/Municipality → Barangay) support.
 *
 * Location lists come from the PSGC static API at https://psgc.gitlab.io/api/.
 * The browser loads them directly (assets/js/ph-address.js); the server re-checks
 * every submitted code and name against the same API before saving.
 */

const PSGC_API_BASE = 'https://psgc.gitlab.io/api/';
const PSGC_CACHE_TTL = 604800; // 7 days
const PH_ADDRESS_NO_PROVINCE = 'none';
const PH_ADDRESS_LEVELS = ['region', 'province', 'city', 'barangay'];

const MSG_PH_LOCATION_UNAVAILABLE = "We couldn't verify your location right now. Please try again in a moment.";

/**
 * Empty structured address, keyed by the form field names.
 */
function phAddressBlank(): array {
    return [
        'street_address' => '',
        'region_code' => '', 'region_name' => '',
        'province_code' => '', 'province_name' => '',
        'city_code' => '', 'city_name' => '',
        'barangay_code' => '', 'barangay_name' => '',
    ];
}

/**
 * Structured address from a users row (or an orders row when $prefix is 'delivery_').
 */
function phAddressFromRow(?array $row, string $prefix = ''): array {
    $address = phAddressBlank();
    if (!$row) {
        return $address;
    }
    $address['street_address'] = (string)($row[$prefix === '' ? 'street_address' : $prefix . 'street'] ?? '');
    foreach (PH_ADDRESS_LEVELS as $level) {
        $address[$level . '_code'] = (string)($row[$prefix . $level . '_code'] ?? '');
        $address[$level . '_name'] = (string)($row[$prefix . $level . '_name'] ?? '');
    }
    return $address;
}

/**
 * True when the row has a complete structured location (as opposed to a legacy free-text address).
 */
function phAddressIsStructured(array $address): bool {
    return $address['region_code'] !== '' && $address['city_code'] !== '' && $address['barangay_code'] !== '';
}

/**
 * Full one-line address: street, barangay, city/municipality, province, region.
 */
function composePhAddress(array $address): string {
    $parts = [];
    foreach (['street_address', 'barangay_name', 'city_name', 'province_name', 'region_name'] as $key) {
        $part = trim((string)($address[$key] ?? ''));
        if ($part !== '') {
            $parts[] = $part;
        }
    }
    return implode(', ', $parts);
}

/**
 * Column => value pairs for UPDATE/INSERT. $prefix '' targets users, 'delivery_' targets orders.
 */
function phAddressColumns(array $address, string $prefix = ''): array {
    $columns = [
        ($prefix === '' ? 'street_address' : $prefix . 'street') => $address['street_address'],
    ];
    foreach (PH_ADDRESS_LEVELS as $level) {
        $code = $address[$level . '_code'];
        $columns[$prefix . $level . '_code'] = ($code === '' || $code === PH_ADDRESS_NO_PROVINCE) ? null : $code;
        $columns[$prefix . $level . '_name'] = ($code === '' || $code === PH_ADDRESS_NO_PROVINCE) ? null : $address[$level . '_name'];
    }
    return $columns;
}

/**
 * Fetch a PSGC list (JSON array), cached on disk. Throws RuntimeException when unavailable.
 */
function psgcFetchList(string $path): array {
    static $memo = [];
    if (isset($memo[$path])) {
        return $memo[$path];
    }
    if (!preg_match('#^(regions|(regions|provinces|cities-municipalities)/\d{9,10}/(provinces|cities-municipalities|barangays))\.json$#', $path)) {
        throw new InvalidArgumentException('Unsupported PSGC path.');
    }

    $dir = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'smiski_psgc';
    $file = $dir . DIRECTORY_SEPARATOR . sha1($path) . '.json';
    $cached = null;
    if (is_file($file)) {
        $cached = json_decode((string)@file_get_contents($file), true);
        if (is_array($cached) && filemtime($file) > time() - PSGC_CACHE_TTL) {
            return $memo[$path] = $cached;
        }
    }

    $body = false;
    $status = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init(PSGC_API_BASE . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'ProjectSmiski/1.0',
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    } else {
        $context = stream_context_create(['http' => ['timeout' => 10, 'header' => "Accept: application/json\r\n"]]);
        $body = @file_get_contents(PSGC_API_BASE . $path, false, $context);
        $status = $body === false ? 0 : 200;
    }

    $data = ($body !== false && $status === 200) ? json_decode((string)$body, true) : null;
    if (is_array($data)) {
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode($data)) !== false && !@rename($tmp, $file)) {
                @unlink($tmp);
            }
        }
        return $memo[$path] = $data;
    }
    if (is_array($cached)) {
        logAppError('PSGC refresh failed, using stale cache', $path . ' (HTTP ' . $status . ')');
        return $memo[$path] = $cached;
    }
    throw new RuntimeException('PSGC lookup failed for ' . $path . ' (HTTP ' . $status . ')');
}

function psgcFind(array $list, string $code): ?array {
    foreach ($list as $row) {
        if (is_array($row) && (string)($row['code'] ?? '') === $code) {
            return $row;
        }
    }
    return null;
}

function psgcNameMatches(array $row, string $submittedName): bool {
    $normalize = function ($value) {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string)$value)), 'UTF-8');
    };
    return $submittedName !== '' && $normalize($row['name'] ?? '') === $normalize($submittedName);
}

/**
 * Validate the street field and the four PSGC selections in $input.
 * Errors are added to $v under the form field names (street_address, region_code, ...).
 * Returns the address: canonical PSGC names when valid, the submitted values otherwise
 * (so the form can be re-rendered). 'full' holds the composed one-line address.
 */
function validatePhAddress(Validator $v, array $input): array {
    $street = $v->text('street_address', [
        'required' => true,
        'min' => 3,
        'max' => 255,
        'minMessage' => 'Please enter your house number, street or building (at least 3 characters).',
    ]);

    $address = phAddressBlank();
    $address['street_address'] = $street;
    foreach (PH_ADDRESS_LEVELS as $level) {
        $code = $input[$level . '_code'] ?? '';
        $name = $input[$level . '_name'] ?? '';
        $address[$level . '_code'] = is_string($code) ? trim($code) : '';
        $address[$level . '_name'] = is_string($name) && mb_check_encoding($name, 'UTF-8')
            ? mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, 100, 'UTF-8')
            : '';
    }

    $invalid = function ($level, $label) use ($v) {
        $v->addError($level . '_code', 'The selected ' . $label . ' is not valid. Please select it again.');
    };
    $isCode = function ($code) {
        return (bool)preg_match('/^\d{9,10}$/', $code);
    };

    $regionCode = $address['region_code'];
    if ($regionCode === '') {
        $v->addError('region_code', 'Please select your region.');
        $address['full'] = '';
        return $address;
    }

    try {
        if (!$isCode($regionCode)) {
            $invalid('region', 'region');
            $address['full'] = '';
            return $address;
        }
        $region = psgcFind(psgcFetchList('regions.json'), $regionCode);
        if (!$region || !psgcNameMatches($region, $address['region_name'])) {
            $invalid('region', 'region');
            $address['full'] = '';
            return $address;
        }
        $address['region_name'] = (string)$region['name'];

        $provinceCode = $address['province_code'];
        $provinces = psgcFetchList('regions/' . $regionCode . '/provinces.json');
        $cities = null;
        if (!$provinces) {
            // NCR and other regions without provinces: cities hang directly off the region.
            if ($provinceCode !== '' && $provinceCode !== PH_ADDRESS_NO_PROVINCE) {
                $invalid('province', 'province');
            } else {
                $address['province_code'] = '';
                $address['province_name'] = '';
                $cities = psgcFetchList('regions/' . $regionCode . '/cities-municipalities.json');
            }
        } elseif ($provinceCode === '') {
            $v->addError('province_code', 'Please select your province.');
        } elseif ($provinceCode === PH_ADDRESS_NO_PROVINCE) {
            // Independent cities outside any province (e.g. City of Isabela, Cotabato City).
            $cities = array_values(array_filter(
                psgcFetchList('regions/' . $regionCode . '/cities-municipalities.json'),
                function ($row) { return is_array($row) && empty($row['provinceCode']); }
            ));
            if (!$cities) {
                $invalid('province', 'province');
                $cities = null;
            }
            $address['province_name'] = '';
        } else {
            $province = $isCode($provinceCode) ? psgcFind($provinces, $provinceCode) : null;
            if (!$province || !psgcNameMatches($province, $address['province_name'])) {
                $invalid('province', 'province');
            } else {
                $address['province_name'] = (string)$province['name'];
                $cities = psgcFetchList('provinces/' . $provinceCode . '/cities-municipalities.json');
            }
        }

        if ($cities === null) {
            $address['full'] = '';
            return $address;
        }

        $cityCode = $address['city_code'];
        if ($cityCode === '') {
            $v->addError('city_code', 'Please select your city or municipality.');
            $address['full'] = '';
            return $address;
        }
        $city = $isCode($cityCode) ? psgcFind($cities, $cityCode) : null;
        if (!$city || !psgcNameMatches($city, $address['city_name'])) {
            $invalid('city', 'city or municipality');
            $address['full'] = '';
            return $address;
        }
        $address['city_name'] = (string)$city['name'];

        $barangayCode = $address['barangay_code'];
        if ($barangayCode === '') {
            $v->addError('barangay_code', 'Please select your barangay.');
            $address['full'] = '';
            return $address;
        }
        $barangay = $isCode($barangayCode)
            ? psgcFind(psgcFetchList('cities-municipalities/' . $cityCode . '/barangays.json'), $barangayCode)
            : null;
        if (!$barangay || !psgcNameMatches($barangay, $address['barangay_name'])) {
            $invalid('barangay', 'barangay');
            $address['full'] = '';
            return $address;
        }
        $address['barangay_name'] = (string)$barangay['name'];
    } catch (RuntimeException $e) {
        logAppError('PSGC validation unavailable', $e);
        $v->addError('region_code', MSG_PH_LOCATION_UNAVAILABLE);
        $address['full'] = '';
        return $address;
    }

    $address['full'] = composePhAddress($address);
    return $address;
}

/**
 * Render the region/province/city/barangay selects plus the street field.
 *
 * Options:
 *   idPrefix  string  prefix for element ids (default 'addr_')
 *   legacy    string  old free-text address to show as a hint when no location is saved yet
 */
function renderPhAddressFields(array $address, array $errors, array $opts = []): string {
    $address += phAddressBlank();
    $id = $opts['idPrefix'] ?? 'addr_';
    $legacy = trim((string)($opts['legacy'] ?? ''));
    $e = function ($value) {
        return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
    };

    $select = function ($level, $label, $placeholder, $requiredMessage) use ($address, $errors, $id, $e) {
        $field = $level . '_code';
        $code = $address[$field];
        $name = $address[$level . '_name'];
        $html = '<div class="field">'
            . '<label for="' . $e($id . $level) . '">' . $e($label) . '</label>'
            . '<select id="' . $e($id . $level) . '" name="' . $e($field) . '" data-ph-level="' . $e($level) . '"'
            . ' class="select' . invalidClass($errors, $field) . '"' . invalidAttr($errors, $field)
            . ' required autocomplete="off" data-msg-required="' . $e($requiredMessage) . '"'
            . ($level !== 'region' && $code === '' ? ' disabled' : '') . '>'
            . '<option value="">' . $e($placeholder) . '</option>';
        if ($code !== '') {
            $text = $code === PH_ADDRESS_NO_PROVINCE ? 'No province (independent city)' : ($name !== '' ? $name : $code);
            $html .= '<option value="' . $e($code) . '" data-name="' . $e($name) . '" selected>' . $e($text) . '</option>';
        }
        $html .= '</select>' . fieldError($errors, $field) . '</div>';
        return $html;
    };

    $html = '<div class="ph-address" data-ph-address>';
    if ($legacy !== '' && !phAddressIsStructured($address)) {
        $html .= '<div class="field-hint ph-address-legacy" data-ph-legacy style="margin:0 0 .9rem;">'
            . '<i class="fa-solid fa-circle-info" aria-hidden="true"></i> Saved address: <span data-ph-legacy-text>' . $e($legacy) . '</span>. '
            . 'Please choose your location from the lists below.</div>';
    } else {
        $html .= '<div class="field-hint ph-address-legacy" data-ph-legacy style="margin:0 0 .9rem; display:none;">'
            . '<i class="fa-solid fa-circle-info" aria-hidden="true"></i> Saved address: <span data-ph-legacy-text></span>. '
            . 'Please choose the location from the lists below.</div>';
    }
    $html .= '<div class="field-row">'
        . $select('region', 'Region', 'Select region', 'Please select your region.')
        . $select('province', 'Province', 'Select province', 'Please select your province.')
        . '</div><div class="field-row">'
        . $select('city', 'City / Municipality', 'Select city or municipality', 'Please select your city or municipality.')
        . $select('barangay', 'Barangay', 'Select barangay', 'Please select your barangay.')
        . '</div>';

    $html .= '<div class="field">'
        . '<label for="' . $e($id . 'street') . '">House no., street, building</label>'
        . '<input type="text" id="' . $e($id . 'street') . '" name="street_address" data-ph-street'
        . ' class="input' . invalidClass($errors, 'street_address') . '"' . invalidAttr($errors, 'street_address')
        . ' required minlength="3" maxlength="255" autocomplete="address-line1"'
        . ' data-msg-minlength="Please enter your house number, street or building (at least 3 characters)."'
        . ' placeholder="e.g. Unit 4B, 123 Mabini St., Green Residences" value="' . $e($address['street_address']) . '">'
        . fieldError($errors, 'street_address')
        . '</div>';

    foreach (PH_ADDRESS_LEVELS as $level) {
        $html .= '<input type="hidden" name="' . $e($level . '_name') . '" data-ph-name="' . $e($level) . '" value="' . $e($address[$level . '_name']) . '">';
    }
    $html .= '</div>';
    return $html;
}
