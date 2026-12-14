<?php

class LearningService
{
    private static bool $schemaChecked = false;

    public static function categories(): array
    {
        return [
            'sleeve' => 'સ્લીવ્સ (Sleeve)',
            'blouse' => 'બ્લાઉઝ (Blouse)',
            'kurti' => 'કુર્તી (Kurti)',
            'chaniya_choli' => 'ચણિયા ચોળી (Chaniya Choli)',
            'other' => 'અન્ય (Other)',
        ];
    }

    public static function ensureSchema(): void
    {
        if (self::$schemaChecked) {
            return;
        }
        $pdo = db();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_designs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                category VARCHAR(60) NOT NULL DEFAULT 'other',
                title VARCHAR(150) NOT NULL,
                description TEXT NULL,
                image_path VARCHAR(255) NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_cat_active (category, is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS student_selected_designs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                student_id INT NOT NULL,
                design_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_student_design (student_id, design_id),
                INDEX idx_student (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS learning_materials (
                id INT AUTO_INCREMENT PRIMARY KEY,
                category VARCHAR(60) NOT NULL DEFAULT 'other',
                title VARCHAR(150) NOT NULL,
                material_type ENUM('image', 'pdf') NOT NULL DEFAULT 'image',
                file_path VARCHAR(255) NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_mat_active (is_active, category)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        self::$schemaChecked = true;
    }
}
