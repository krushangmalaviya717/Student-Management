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
                'students.waiting_list'    => 'View Waiting List',
                'students.pause_resume'    => 'Pause / Hold & Resume Course',
                'students.batch_mode'      => 'Switch Single / Double Batch & +Extra Batch',
                'students.extend'          => 'Extend Course & Manage Extensions',
                'students.fees_edit'       => 'Edit Student Fee Structure & Alumni Re-Enroll',
                'students.complete_reopen' => 'Mark Course Completed',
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
                'payments.delete'         => 'Cancel / Delete Receipts (OTP Required)',
                'payments.manual_receipt' => 'Issue Manual / Temp Receipts',
                'expenses.view'           => 'View Daily Expenses & Closing Report',
            ],
        ],
        'reports' => [
            'title' => 'Reports',
            'items' => [
                'reports.view'   => 'View Financial & Batch Reports',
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
                'import.manage'   => 'Data Import (CSV / Excel)',
            ],
        ],
    ];
}

/**
 * General sub-page / sub-option dropdowns nested directly under parent permissions.
 * - 'requires_parent' => true: parent stays checked when any child is checked (e.g. view -> export/manage).
 * - 'requires_parent' => false: parent means "Full Access (All Sub-Tabs)" and is checked only when all children are checked.
 */
function get_permission_sub_options(): array
{
    return [
        'students.view' => [
            'requires_parent' => true,
            'items' => [
                'students.export' => 'Export Students Directory CSV',
                'students.print'  => 'Print Official Form / Invoice / Receipt',
            ],
        ],
        'students.waiting_list' => [
            'requires_parent' => true,
            'items' => [
                'students.confirm_joining' => 'Confirm Joining & Allot Batch',
            ],
        ],
        'payments.history' => [
            'requires_parent' => true,
            'items' => [
                'payments.export' => 'Export Payment History / Dues CSV',
            ],
        ],
        'expenses.view' => [
            'requires_parent' => true,
            'items' => [
                'expenses.manage' => 'Add / Delete Daily Expenses & Send Report',
            ],
        ],
        'reports.view' => [
            'requires_parent' => true,
            'items' => [
                'reports.export' => 'Export Reports CSV',
            ],
        ],
        'settings.manage' => [
            'requires_parent' => false,
            'items' => [
                'settings.form_fields' => 'Form Fields Customizer (Show/Hide & Required)',
                'settings.branding'    => 'Institute Branding & Print Rules',
                'settings.fees'        => 'Fees, Course Plans & Extension Rate',
                'settings.course'      => 'Course Duration & Batch Rules',
                'settings.numbering'   => 'Document & Receipt Numbering',
                'settings.whatsapp'    => 'Admin WhatsApp & OTP Numbers (Sensitive)',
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
    foreach (get_permission_sub_options() as $subCfg) {
        foreach (array_keys($subCfg['items']) as $childKey) {
            $keys[] = $childKey;
        }
    }
    return array_values(array_unique($keys));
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
