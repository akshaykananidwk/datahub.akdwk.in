<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Rule-based validator. Rules: required, string, int, numeric, email, min:n, max:n,
 * between:a,b, in:a,b,c, url, bool, uuid, regex:/.../, array
 */
final class Validator
{
    public static function validate(array $data, array $rules): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleStr) {
            $rulesList = is_array($ruleStr) ? $ruleStr : explode('|', $ruleStr);
            $value = $data[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $present = !($value === null || $value === '' || $value === []);
            if (!$present) {
                if (in_array('required', $rulesList, true)) {
                    $errors[$field] = 'This field is required.';
                }
                $clean[$field] = null;
                continue;
            }
            foreach ($rulesList as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $err = self::check($name, $arg, $value);
                if ($err !== null) {
                    $errors[$field] = $err;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $clean[$field] = match (true) {
                    in_array('int', $rulesList, true) => (int)$value,
                    in_array('numeric', $rulesList, true) => (float)$value,
                    in_array('bool', $rulesList, true) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                    default => $value,
                };
            }
        }
        if ($errors) {
            throw HttpException::validation($errors, (string)reset($errors) === '' ? 'Validation failed' : 'Validation failed: ' . implode(', ', array_keys($errors)));
        }
        return $clean;
    }

    private static function check(string $name, ?string $arg, mixed $v): ?string
    {
        return match ($name) {
            'required', 'nullable' => null,
            'string' => is_string($v) ? null : 'Must be text.',
            'array' => is_array($v) ? null : 'Must be a list.',
            'int' => filter_var($v, FILTER_VALIDATE_INT) !== false ? null : 'Must be a whole number.',
            'numeric' => is_numeric($v) ? null : 'Must be a number.',
            'bool' => in_array($v, [true, false, 0, 1, '0', '1', 'true', 'false', 'on', 'off', 'yes', 'no'], true) ? null : 'Must be yes/no.',
            'email' => filter_var($v, FILTER_VALIDATE_EMAIL) ? null : 'Must be a valid email address.',
            'url' => filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', (string)$v) ? null : 'Must be a valid http(s) URL.',
            'uuid' => is_string($v) && Uuid::valid($v) ? null : 'Invalid identifier.',
            'min' => self::size($v) >= (float)$arg ? null : "Must be at least $arg" . (is_numeric($v) && !is_string($v) ? '' : (is_numeric($v) ? '' : ' characters')) . '.',
            'max' => self::size($v) <= (float)$arg ? null : "Must be at most $arg" . (is_numeric($v) ? '' : ' characters') . '.',
            'between' => (function () use ($v, $arg) {
                [$a, $b] = explode(',', (string)$arg);
                $s = self::size($v);
                return $s >= (float)$a && $s <= (float)$b ? null : "Must be between $a and $b.";
            })(),
            'in' => in_array((string)$v, explode(',', (string)$arg), true) ? null : 'Invalid choice.',
            'regex' => preg_match((string)$arg, (string)$v) ? null : 'Invalid format.',
            default => throw new \LogicException("Unknown rule $name"),
        };
    }

    private static function size(mixed $v): float
    {
        if (is_array($v)) return count($v);
        if (is_numeric($v)) return (float)$v;
        return mb_strlen((string)$v);
    }
}
