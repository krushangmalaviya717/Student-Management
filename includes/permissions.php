<?php
/**
 * Granular RBAC Permissions Registry
 * Defines all modules, permission keys, labels, and default role presets.
 */

function get_permission_groups(): array
{
    return [
        'dashboard' => [
            'title' => 'Dashboard & Overview',
            'items' => [
                'dashboard.view'           => 'View Dashboard & Batch Occupancy',
                'dashboard.financial_kpis' => 'View Financial & Pending Invoice KPIs',
            ],
        ],
        'students' => [
            'title' => 'Students & Course Actions',
            'items' => [
                'students.view'            => 'View Students List & Profile',
                'students.create'          => 'New Student Registration (Add Student)',
                'students.edit'            => 'Edit Student Details & Photo',
                'students.delete'          => 'Delete Student Record',
                'students.export'          => 'Export Students Directory CSV',
                'students.waiting_list'    => 'View Waiting List',
                'students.confirm_joining' => 'Confirm Joining & Allot Batch',
                'students.pause_resume'    => 'Pause / Hold & Resume Course',
                'students.batch_mode'      => 'Switch Single / Double Batch & +Extra Batch',
                'students.extend'          => 'Extend Course & Manage Extensions',
                'students.fees_edit'       => 'Edit Student Fee Structure & Alumni Re-Enroll',
                'students.complete_reopen' => 'Mark Course Completed / Reopen Course',
                'students.print'           => 'Print Official Form / Invoice / Receipt',
            ],
        ],
        'batches' => [
            'title' => 'Batches',
            'items' => [
                'batches.view'   => 'View Batches & Seat Occupancy',
                'batches.manage' => 'Create / Edit / Toggle Batch Status',
                'batches.delete' => 'Delete Batches',
                'batches.export' => 'Export Batches CSV',
            ],
        ],
        'staff' => [
            'title' => 'Staff & HR',
            'items' => [
                'staff.view'       => 'View Staff Directory',
                'staff.manage'     => 'Add / Edit / Toggle Staff',
                'staff.delete'     => 'Delete Staff Record',
                'staff.attendance' => 'Mark & View Staff Attendance',
                'staff.payroll'    => 'View & Manage Payroll / Salary',
                'holidays.manage'  => 'View & Apply Institute Holidays',
                'holidays.delete'  => 'Delete / Revert Institute Holidays',
            ],
        ],
        'payments' => [
            'title' => 'Finance & Payments',
            'items' => [
                'payments.collect'        => 'Collect Student Payments (OTP Required)',
                'payments.history'        => 'View Payment History & Receipts',
                'payments.export'         => 'Export Payment History / Dues CSV',
                'payments.delete'         => 'Cancel / Delete Receipts (OTP Required)',
                'payments.manual_receipt' => 'Issue Manual / Temp Receipts',
                'expenses.view'           => 'View Daily Expenses & Closing Report',
                'expenses.manage'         => 'Add / Delete Daily Expenses & Send Report',
            ],
        ],
        'reports' => [
            'title' => 'Reports',
            'items' => [
                'reports.view'   => 'View Financial & Batch Reports',
                'reports.export' => 'Export Reports CSV',
            ],
        ],
        'communication' => [
            'title' => 'Communication',
            'items' => [
                'requests.manage' => 'Approve / Reject Leave & Extension Requests',
                'notices.manage'  => 'Create & Manage Student Notices',
            ],
        ],
        'administration' => [
            'title' => 'Administration',
            'items' => [
                'roles.manage'    => 'Manage Roles & Permissions',
                'users.manage'    => 'Manage System Users',
                'settings.manage' => 'System Settings & Fee Plans',
                'audit.view'      => 'View Audit Log',
                'import.manage'   => 'Data Import',
            ],
        ],
    ];
}

function all_permission_keys(): array
{
    $keys = [];
    foreach (get_permission_groups() as $group) {
        foreach (array_keys($group['items']) as $key) {
            $keys[] = $key;
        }
    }
    return $keys;
}

function default_permissions_for_role(string $roleName): array
{
    if ($roleName === 'super_admin') {
        return all_permission_keys();
    }
    if ($roleName === 'admin') {
        return [
            'dashboard.view', 'dashboard.financial_kpis',
            'students.view', 'students.create', 'students.edit', 'students.delete', 'students.export',
            'students.waiting_list', 'students.confirm_joining', 'students.pause_resume',
            'students.batch_mode', 'students.extend', 'students.fees_edit',
            'students.complete_reopen', 'students.print',
            'batches.view', 'batches.manage', 'batches.delete', 'batches.export',
            'staff.view', 'staff.manage', 'staff.delete', 'staff.attendance', 'staff.payroll',
            'holidays.manage', 'holidays.delete',
            'payments.collect', 'payments.history', 'payments.export', 'payments.delete', 'payments.manual_receipt',
            'expenses.view', 'expenses.manage',
            'reports.view', 'reports.export',
            'requests.manage', 'notices.manage',
        ];
    }
    // Default minimal permissions for basic staff
    return [
        'dashboard.view',
        'students.view',
        'students.waiting_list',
        'batches.view',
        'requests.manage',
        'notices.manage',
    ];
}
