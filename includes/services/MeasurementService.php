<?php

class MeasurementService
{
    private static bool $schemaChecked = false;

    public static function categories(): array
    {
        return [
            'blouse' => 'બ્લાઉઝ (Blouse)',
            'kurti' => 'કુરતી / ડ્રેસ (Kurti)',
            'chaniya_choli' => 'ચણિયા ચોળી',
            'pant' => 'પેન્ટ / સલવાર',
            'other' => 'અન્ય',
        ];
    }

    public static function fields(): array
    {
        return [
            'length' => 'લંબાઈ (Length)',
            'chest' => 'છાતી (Chest)',
            'waist' => 'કમર (Waist)',
            'hip' => 'સીટ / હિપ (Hip)',
            'shoulder' => 'શોલ્ડર (Shoulder)',
            'sleeve_len' => 'બાય લંબાઈ (Sleeve)',
            'sleeve_round' => 'બાય ગોળાઈ (Mori)',
            'armhole' => 'આર્મહોલ (Armhole)',
            'front_neck' => 'આગળનું ગળું (Front)',
            'back_neck' => 'પાછળનું ગળું (Back)',
        ];
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        db()->exec("
            CREATE TABLE IF NOT EXISTS student_measurements (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_id INT NOT NULL,
                title VARCHAR(120) NOT NULL,
                category VARCHAR(40) NOT NULL DEFAULT 'blouse',
                measurements_json TEXT NOT NULL,
                notes VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_student_id (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        self::$schemaChecked = true;
    }
}
