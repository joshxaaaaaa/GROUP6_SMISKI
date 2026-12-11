<?php

class Validator {
    private $data;
    private $errors = [];

    public function __construct(array $data) {
        $this->data = $data;
    }

    public function fails()  { return !empty($this->errors); }
    public function errors() { return $this->errors; }
    public function hasError($field) { return isset($this->errors[$field]); }

    public function addError($field, $message) {
        if (!isset($this->errors[$field])) {
            $this->errors[$field] = $message;
        }
    }

    private function raw($field) {
        if (!array_key_exists($field, $this->data) || $this->data[$field] === null) {
            return '';
        }
        $value = $this->data[$field];
        if (is_array($value) || is_object($value)) {
            return null;
        }
        return (string)$value;
    }

    public function text($field, array $o = []) {
        $value = $this->raw($field);
        if ($value === null || !mb_check_encoding($value, 'UTF-8')) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return '';
        }
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        if (empty($o['multiline'])) {
            $value = preg_replace('/[\n\t]+/', ' ', $value);
        }
        $value = trim($value);

        if ($value === '') {
            if (!empty($o['required'])) {
                $this->addError($field, $o['emptyMessage'] ?? MSG_REQUIRED);
            }
            return '';
        }
        $len = mb_strlen($value, 'UTF-8');
        if (isset($o['min']) && $len < $o['min']) {
            $this->addError($field, $o['minMessage'] ?? ('This field must be at least ' . $o['min'] . ' characters long.'));
        } elseif (isset($o['max']) && $len > $o['max']) {
            $this->addError($field, $o['maxMessage'] ?? ('This field must not exceed ' . $o['max'] . ' characters.'));
        } elseif (isset($o['pattern']) && !preg_match($o['pattern'], $value)) {
            $this->addError($field, $o['patternMessage'] ?? MSG_INVALID_OPERATION);
        }
        return $value;
    }

    public function message($field, array $o = []) {
        $max = $o['max'] ?? 2000;
        return $this->text($field, $o + [
            'multiline'    => true,
            'emptyMessage' => MSG_EMPTY,
            'max'          => $max,
            'maxMessage'   => MSG_TOO_LONG_MESSAGE . ' (Maximum ' . $max . ' characters.)',
        ]);
    }

    public function personName($field, array $o = []) {
        return $this->text($field, $o + [
            'required'       => true,
            'min'            => 2,
            'max'            => 100,
            'pattern'        => "/^[\\p{L}\\p{M}][\\p{L}\\p{M} .'\\x{2019}\\-]*$/u",
            'patternMessage' => MSG_NAME,
        ]);
    }

    public function email($field, array $o = []) {
        $value = $this->text($field, $o + ['required' => true, 'max' => 100, 'maxMessage' => 'Email address must not exceed 100 characters.']);
        if ($value === '' || $this->hasError($field)) {
            return $value;
        }
        if (filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            $this->addError($field, MSG_EMAIL);
        }
        return strtolower($value);
    }

    public function phone($field, array $o = []) {
        $value = $this->text($field, $o + ['required' => true]);
        if ($value === '' || $this->hasError($field)) {
            return $value;
        }
        if (!isValidPhone($value)) {
            $this->addError($field, MSG_PHONE . ' (7 to 15 digits)');
        }
        return $value;
    }

    public function newPassword($field, array $messages = []) {
        $value = $this->raw($field);
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return '';
        }
        if (trim($value) === '') {
            $this->addError($field, $messages['required'] ?? MSG_REQUIRED);
        } elseif (strlen($value) < 8) {
            $this->addError($field, $messages['short'] ?? MSG_PASSWORD_SHORT);
        } elseif (!preg_match('/^[A-Za-z0-9!@#$%^&*_-]+$/D', $value)
            || !preg_match('/[A-Z]/', $value)
            || !preg_match('/[a-z]/', $value)
            || !preg_match('/[0-9]/', $value)
            || !preg_match('/[!@#$%^&*_-]/', $value)
            || passwordHasWeakPattern($value)) {
            $this->addError($field, $messages['requirements'] ?? MSG_PASSWORD_WEAK);
        }
        return $value;
    }

    public function loginPassword($field) {
        $value = $this->raw($field);
        if ($value === null || trim($value) === '') {
            $this->addError($field, MSG_REQUIRED);
            return '';
        }
        return $value;
    }

    public function confirmation($field, $expected, array $messages = []) {
        $value = $this->raw($field);
        if ($value === null || $value === '') {
            $this->addError($field, $messages['required'] ?? MSG_REQUIRED);
        } elseif (!hash_equals((string)$expected, $value)) {
            $this->addError($field, $messages['mismatch'] ?? MSG_PASSWORD_MISMATCH);
        }
        return $value;
    }

    public function int($field, array $o = []) {
        $value = $this->raw($field);
        $message = $o['message'] ?? 'Please enter a whole number.';
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($o['required'] ?? true) {
                $this->addError($field, MSG_REQUIRED);
            }
            return null;
        }
        if (!preg_match('/^-?\d{1,10}$/', $value)) {
            $this->addError($field, $message);
            return null;
        }
        $int = (int)$value;
        if (isset($o['min']) && $int < $o['min']) {
            $this->addError($field, $o['minMessage'] ?? $message);
            return null;
        }
        if (isset($o['max']) && $int > $o['max']) {
            $this->addError($field, $o['maxMessage'] ?? ('Value must not be greater than ' . number_format($o['max']) . '.'));
            return null;
        }
        return $int;
    }

    public function id($field) {
        return $this->int($field, ['min' => 1, 'max' => 2147483647, 'message' => MSG_INVALID_OPERATION, 'minMessage' => MSG_INVALID_OPERATION, 'maxMessage' => MSG_INVALID_OPERATION]);
    }

    public function money($field, array $o = []) {
        $value = $this->raw($field);
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($o['required'] ?? true) {
                $this->addError($field, MSG_REQUIRED);
            }
            return null;
        }
        if ($value[0] === '-') {
            $this->addError($field, $o['negativeMessage'] ?? 'Amount cannot be negative.');
            return null;
        }
        if (!preg_match('/^\d{1,8}(\.\d{1,2})?$/', $value)) {
            $this->addError($field, 'Please enter a valid amount with up to 2 decimal places.');
            return null;
        }
        $amount = round((float)$value, 2);
        if (isset($o['min']) && $amount < $o['min']) {
            $this->addError($field, $o['minMessage'] ?? ('Amount must be at least ' . number_format($o['min'], 2) . '.'));
            return null;
        }
        if (isset($o['max']) && $amount > $o['max']) {
            $this->addError($field, $o['maxMessage'] ?? ('Amount must not exceed ' . number_format($o['max'], 2) . '.'));
            return null;
        }
        return $amount;
    }

    public function choice($field, array $allowed, array $o = []) {
        $value = $this->raw($field);
        if ($value === null) {
            $this->addError($field, MSG_INVALID_OPERATION);
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            if ($o['required'] ?? true) {
                $this->addError($field, $o['requiredMessage'] ?? MSG_REQUIRED);
            }
            return null;
        }
        if (!in_array($value, array_map('strval', $allowed), true)) {
            $this->addError($field, $o['message'] ?? MSG_INVALID_CHOICE);
            return null;
        }
        return $value;
    }
}
