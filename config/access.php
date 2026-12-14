<?php

$modules = [
    'notifications' => 'Notifications and reminders',
    'enquiries' => 'Enquiries',
    'clients' => 'Clients',
    'agents' => 'Agents',
    'work-orders' => 'Work orders',
    'services' => 'Services',
    'fees' => 'Fees',
    'documents' => 'Documents',
    'applications' => 'Applications',
    'notices' => 'Notices and queries',
    'invoices' => 'Invoices',
    'payments' => 'Payments and receipts',
    'expenses' => 'Expenses',
    'revenue' => 'Revenue and profit',
    'compliance' => 'Compliance',
    'authorizations' => 'Authorizations and returns',
    'bank-guarantees' => 'Bank guarantees',
    'treatment-plants' => 'ETP, STP and APCS',
    'site-visits' => 'Site visits',
    'tasks' => 'Tasks and staff',
    'communications' => 'WhatsApp and email',
    'reports' => 'Reports',
    'automation' => 'Automation',
    'users' => 'Users and permissions',
    'settings' => 'Settings',
    'audit' => 'Audit logs',
];

$permissions = [];

foreach ($modules as $module => $label) {
    $permissions[] = [
        'slug' => $module.'.view',
        'module' => $module,
        'name' => 'View '.$label,
    ];
    $permissions[] = [
        'slug' => $module.'.manage',
        'module' => $module,
        'name' => 'Manage '.$label,
    ];
}

foreach ([
    'view' => 'View follow-ups',
    'create' => 'Create follow-ups',
    'edit' => 'Edit follow-ups',
    'delete' => 'Delete follow-ups',
    'complete' => 'Complete follow-ups',
] as $ability => $name) {
    $permissions[] = [
        'slug' => 'follow-ups.'.$ability,
        'module' => 'follow-ups',
        'name' => $name,
    ];
}

foreach ([
    'documents.collect' => ['documents', 'Collect documents'],
    'documents.verify' => ['documents', 'Verify documents'],
    'workflows.view' => ['workflows', 'View workflows'],
    'workflows.manage' => ['workflows', 'Manage workflows'],
    'enquiries.export' => ['enquiries', 'Export enquiry reports'],
] as $slug => [$module, $name]) {
    $permissions[] = [
        'slug' => $slug,
        'module' => $module,
        'name' => $name,
    ];
}

$followUpManage = [
    'follow-ups.view',
    'follow-ups.create',
    'follow-ups.edit',
    'follow-ups.delete',
    'follow-ups.complete',
];

$grant = function (array $manage, array $view): array {
    $slugs = [];

    foreach ($manage as $module) {
        $slugs[] = $module.'.view';
        $slugs[] = $module.'.manage';
    }

    foreach ($view as $module) {
        $slugs[] = $module.'.view';
    }

    return array_values(array_unique($slugs));
};

return [

    'permissions' => $permissions,

    'roles' => [
        'super-admin' => [
            'name' => 'Super Admin',
            'portal' => 'admin',
            'description' => 'Full access to organisation administration.',
            'permissions' => '*',
        ],
        'office-manager' => [
            'name' => 'Office Manager',
            'portal' => 'staff',
            'description' => 'Runs daily client work and reviews financial activity.',
            'permissions' => array_values(array_unique(array_merge($grant(
                ['notifications', 'enquiries', 'clients', 'agents', 'work-orders', 'services', 'fees', 'documents', 'applications', 'notices', 'communications', 'reports', 'tasks', 'site-visits', 'compliance'],
                ['invoices', 'payments', 'expenses', 'revenue', 'authorizations', 'bank-guarantees', 'treatment-plants'],
            ), $followUpManage, ['documents.collect', 'documents.verify', 'workflows.view', 'workflows.manage', 'enquiries.export']))),
        ],
        'accounts' => [
            'name' => 'Accounts',
            'portal' => 'staff',
            'description' => 'Records invoices, receipts and expenses.',
            'permissions' => array_values(array_unique(array_merge($grant(
                ['invoices', 'payments', 'expenses', 'revenue'],
                ['clients', 'agents', 'work-orders', 'enquiries', 'reports', 'notifications'],
            ), ['follow-ups.view', 'enquiries.export']))),
        ],
        'consultant' => [
            'name' => 'Consultant',
            'portal' => 'staff',
            'description' => 'Prepares applications, compliance and site work.',
            'permissions' => array_values(array_unique(array_merge($grant(
                ['enquiries', 'work-orders', 'documents', 'applications', 'notices', 'compliance', 'authorizations', 'bank-guarantees', 'treatment-plants', 'site-visits', 'tasks'],
                ['clients', 'agents', 'services', 'fees', 'notifications', 'reports'],
            ), $followUpManage, ['documents.collect', 'documents.verify', 'workflows.view', 'enquiries.export']))),
        ],
        'office-executive' => [
            'name' => 'Office Executive',
            'portal' => 'staff',
            'description' => 'Receives enquiries and collects client documents.',
            'permissions' => array_values(array_unique(array_merge($grant(
                ['enquiries', 'clients', 'agents', 'documents', 'tasks', 'notifications'],
                ['work-orders', 'services', 'fees', 'communications'],
            ), $followUpManage, ['documents.collect']))),
        ],
    ],

];
