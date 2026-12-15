<?php

declare(strict_types=1);

namespace App\Import;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

#final class RowValidator
class RowValidator
{
    private const ALLOWED_ROLES = ['student', 'teacher', 'assistant'];
    private const ALLOWED_STATUSES = ['active', 'suspended'];

    private readonly DateTimeZone $defaultTz;
    private readonly DateTimeZone $utcTz;

    public function __construct(string $defaultTimezone = 'Pacific/Auckland')
    {
        $this->defaultTz = new DateTimeZone($defaultTimezone);
        $this->utcTz = new DateTimeZone('UTC');
    }

    /**
     * @param array<string, string> $raw
     * @return array{valid: bool, data?: array<string, mixed>, reason?: string}
     */
    public function validateAndNormalize(array $raw): array
    {
        $email = strtolower(trim($raw['email'] ?? ''));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ['valid' => false, 'reason' => 'Invalid email format'];
        }

        $firstName = trim($raw['first_name'] ?? '');    
        $lastName = trim($raw['last_name'] ?? '');
        // if ($firstName === '' || $lastName === '') {
        //     return ['valid' => false, 'reason' => 'Missing first_name or last_name'];
        // } 
        if ($firstName === '') {
            return ['valid' => false, 'reason' => 'Missing first_name'];
        }


        $courseCode = strtoupper(trim($raw['course_code'] ?? ''));
        if ($courseCode === '' || !preg_match('/^[A-Z0-9_-]{2,50}$/', $courseCode)) {
            return ['valid' => false, 'reason' => 'Invalid or missing course_code'];
        }

        $role = strtolower(trim($raw['role'] ?? ''));
        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            return ['valid' => false, 'reason' => "Invalid role: {$role}"];
        }

        $status = strtolower(trim($raw['status'] ?? ''));
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            return ['valid' => false, 'reason' => "Invalid status: {$status}"];
        }

        $startsAt = $this->parseToUtc($raw['starts_at'] ?? '');
        if ($startsAt === null) {
            return ['valid' => false, 'reason' => 'Invalid or missing starts_at'];
        }

        $endsAtRaw = trim($raw['ends_at'] ?? '');
        $endsAt = null;
        if ($endsAtRaw !== '') {
            $endsAt = $this->parseToUtc($endsAtRaw);
            if ($endsAt === null) {
                return ['valid' => false, 'reason' => 'Invalid ends_at timestamp'];
            }
            if ($endsAt < $startsAt) {
                return ['valid' => false, 'reason' => 'ends_at cannot be earlier than starts_at'];
            }
        }

        $sourceUpdatedAt = $this->parseToUtc($raw['source_updated_at'] ?? '');
        if ($sourceUpdatedAt === null) {
            return ['valid' => false, 'reason' => 'Invalid or missing source_updated_at'];
        }

        $notes = trim($raw['notes'] ?? '');

        return [
            'valid' => true,
            'data' => [
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'course_code' => $courseCode,
                'role' => $role,
                'status' => $status,
                'starts_at' => $startsAt->format('Y-m-d H:i:sP'),
                'ends_at' => $endsAt?->format('Y-m-d H:i:sP'),
                'source_updated_at' => $sourceUpdatedAt->format('Y-m-d H:i:sP'),
                'source_updated_ts' => $sourceUpdatedAt->getTimestamp(),
                'notes' => $notes === '' ? null : $notes,
            ],
        ];
    }

    private function parseToUtc(string $value): ?DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        // Pattern ISO-8601 (YYYY-MM-DDTHH:MM:SS or with offset)
        if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})?$/', $value)) {
            return null;
        }

        try {
            $dt = new DateTimeImmutable($value, $this->defaultTz);

            //this to prevent invalid date like 2023-02-30 to be accepted as 2023-03-02
            $errors = DateTimeImmutable::getLastErrors();
            if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                return null;
            }
            return $dt->setTimezone($this->utcTz);
        } catch (Throwable) {
            return null;
        }
    }
}