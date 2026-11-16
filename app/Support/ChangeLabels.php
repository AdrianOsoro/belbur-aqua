<?php

namespace App\Support;

/**
 * What each logged customer, connection and meter field is called on screen (activity log entries). Shared by
 * the customer's history and timeline, so neither shows a database column name such as "connected at".
 */
final class ChangeLabels
{
    public const LABELS = [
        'customer_number' => 'Customer number', 'name' => 'Name', 'phone' => 'Phone', 'status' => 'Status',
        'legacy_customer_id' => 'Spreadsheet CustomerID', 'sms_opt_out' => 'Announcements', 'kind' => 'Customer type',
        'id_number' => 'ID or registration no.', 'kra_pin' => 'KRA PIN', 'alt_phone' => 'Second phone', 'email' => 'Email',
        'landlord_name' => 'Landlord', 'landlord_phone' => 'Landlord phone',
        'connection_number' => 'Connection number', 'zone' => 'Zone', 'address' => 'Premises / address',
        'connected_at' => 'Connected on', 'tariff_category' => 'Tariff',
        'installed_at' => 'Installed on', 'initial_reading' => 'Initial reading', 'removed_at' => 'Removed on',
        'final_reading' => 'Final reading', 'removal_reason' => 'Reason removed',
        'standard_fee' => 'Standard fee', 'piping_fee' => 'Piping fee', 'assessed_at' => 'Assessed on', 'notes' => 'Notes',
    ];

    /** The field's name on screen, or null for fields not shown (ids, who recorded it). */
    public static function for(string $field): ?string
    {
        return self::LABELS[$field] ?? null;
    }
}
