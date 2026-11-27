<?php
class CustomFieldDateDefault {
    public static function calculate($source, $field) {
        if (!is_string($source) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2})?)?$/D', $source)) {
            return '';
        }

        try {
            $date = new DateTimeImmutable($source);
            $errors = DateTimeImmutable::getLastErrors();
            if (!empty($errors['warning_count']) || !empty($errors['error_count'])) return '';

            $units = array('days', 'weeks', 'months', 'years');
            $unitIndex = filter_var($field['default_date_type'] ?? 0, FILTER_VALIDATE_INT);
            $unit = $units[$unitIndex] ?? 'days';
            $offset = (int)filter_var($field['default_date_number'] ?? 0, FILTER_VALIDATE_INT);
            $date = $date->modify(sprintf('%+d %s', $offset, $unit));
            if (!$date) return '';

            return $date->format((int)($field['field_type'] ?? 5) === 6 ? 'Y-m-d\TH:i' : 'Y-m-d');
        } catch (Exception $error) {
            return '';
        }
    }
}
