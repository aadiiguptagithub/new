<?php

// Presentation metadata only. Business data and authorization remain server-owned.
return [
    'workspace' => [
        'dashboard' => [
            'id' => 'dashboard',
            'group' => 'Overview',
            'title' => 'Dashboard',
            'description' => 'Track enquiries, quotation approvals and confirmed client projects.',
            'kind' => 'dashboard',
            'columns' => [
                'Name',
                'Source',
                'Status',
                'Next step',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'kpis' => [
                'Leads',
                'Clients',
                'Confirmed projects',
                'Approved value',
            ],
            'links' => [
                'leads',
                'today-work',
            ],
            'section' => 'Recent enquiries',
            'primary' => true,
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'today-work' => [
            'id' => 'today-work',
            'group' => 'Overview',
            'title' => 'Today’s Work',
            'description' => 'All scheduled follow-ups and quotations across your workspace.',
            'kind' => 'dashboard',
            'columns' => [
                'Task',
                'Contact / project',
                'Due date',
                'Type',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Task type',
                    'type' => 'select',
                    'options' => [
                        'Lead follow-up',
                        'Client follow-up',
                        'Site visit',
                        'Quotation',
                    ],
                ],
                [
                    'label' => 'Due date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Time',
                    'type' => 'time',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Notes',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'New task',
            'module' => 'Day 3–5',
            'kpis' => [
                'Due today',
                'Overdue',
                'Upcoming',
                'Completed',
            ],
            'tabs' => [
                'Today',
                'Overdue',
                'Upcoming',
                'Completed',
                'All',
            ],
            'section' => 'Work schedule',
            'primary' => true,
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'leads' => [
            'id' => 'leads',
            'group' => 'Sales',
            'title' => 'Leads & Client Conversion',
            'description' => 'Manage enquiries, conversations, BOQ and quotation approvals in one place.',
            'kind' => 'table',
            'columns' => [
                'Lead / contact',
                'Service / property',
                'Source',
                'Status',
                'Priority',
                'Follow-up',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Full name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Phone',
                    'type' => 'tel',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Service',
                    'type' => 'select',
                    'options' => [
                        'Interior design',
                        'Renovation',
                        'Commercial',
                    ],
                ],
                [
                    'label' => 'Property type',
                    'type' => 'select',
                    'options' => [
                        'Apartment',
                        'Villa',
                        'Office',
                        'Retail',
                    ],
                ],
                [
                    'label' => 'City',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Source',
                    'type' => 'select',
                    'options' => [
                        'Meta',
                        'Facebook',
                        'Instagram',
                        'Google Ads',
                        'WhatsApp',
                        'Organic website',
                        'Referral',
                    ],
                ],
                [
                    'label' => 'Campaign',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Ad Set',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Ad Group',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Ad ID',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Form ID',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Requirements',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Add New Lead',
            'module' => 'Day 3–5',
            'kpis' => [
                'Total leads',
                'Interested',
                'Follow-ups due',
                'Quotation approvals',
            ],
            'links' => [
                'lead-detail',
                'site-visits',
            ],
            'filter' => 'attribution',
            'primary' => true,
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'lead-detail' => [
            'id' => 'lead-detail',
            'group' => 'Sales',
            'title' => 'Lead details',
            'description' => 'Requirements, conversations, questionnaire responses and commercial activity.',
            'kind' => 'lead',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Full name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Phone',
                    'type' => 'tel',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'City',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Property type',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Requirements',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'tabs' => [
                'Overview',
                'Conversations',
                'Requirements',
                'BOQ & quotations',
                'Activity',
            ],
            'links' => [
                'call-outcome',
                'boq',
                'quotations',
            ],
            'section' => 'Lead profile',
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'call-outcome' => [
            'id' => 'call-outcome',
            'group' => 'Sales',
            'title' => 'Call outcome',
            'description' => 'Record the conversation, schedule the next step and customize a questionnaire.',
            'kind' => 'call',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Outcome',
                    'type' => 'select',
                    'options' => [
                        'Interested',
                        'Call back',
                        'Site visit',
                        'Not interested',
                        'No answer',
                    ],
                ],
                [
                    'label' => 'Conversation notes',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Callback date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Callback time',
                    'type' => 'time',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Site visit date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Visit address',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'questionnaires',
                'site-visits',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'site-visits' => [
            'id' => 'site-visits',
            'group' => 'Sales',
            'title' => 'Site Visits',
            'description' => 'Manage scheduled visits, site requirements and lead follow-up.',
            'kind' => 'table',
            'columns' => [
                'Lead / contact',
                'Visit date',
                'Time',
                'Location',
                'Assigned to',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Lead',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Visit date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Visit time',
                    'type' => 'time',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Address',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Assigned to',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Status',
                    'type' => 'select',
                    'options' => [
                        'Scheduled',
                        'Completed',
                        'Cancelled',
                    ],
                ],
                [
                    'label' => 'Visit notes',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create site visit',
            'module' => 'Day 3–5',
            'statuses' => [
                'Scheduled',
                'Completed',
                'Cancelled',
            ],
            'links' => [
                'lead-detail',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'clients' => [
            'id' => 'clients',
            'group' => 'Sales',
            'title' => 'Clients',
            'description' => 'Manage converted customers and their confirmed projects.',
            'kind' => 'table',
            'columns' => [
                'Client / contact',
                'Location',
                'Projects',
                'Last activity',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Client name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Phone',
                    'type' => 'tel',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Address',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'City',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Remarks',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create clients',
            'module' => 'Day 3–5',
            'links' => [
                'client-detail',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'client-detail' => [
            'id' => 'client-detail',
            'group' => 'Sales',
            'title' => 'Client workspace',
            'description' => 'Client profile, linked enquiries, projects and private documents.',
            'kind' => 'detail',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Client name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Phone',
                    'type' => 'tel',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Address',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'tabs' => [
                'Overview',
                'Projects',
                'Documents',
                'Activity',
            ],
            'links' => [
                'documents',
                'projects',
            ],
            'section' => 'Client overview',
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'projects' => [
            'id' => 'projects',
            'group' => 'Sales',
            'title' => 'Projects',
            'description' => 'Confirmed projects created after final quotation approval.',
            'kind' => 'table',
            'columns' => [
                'Project',
                'Client',
                'Type',
                'Location',
                'Quotation',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Project name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Client',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Project type',
                    'type' => 'select',
                    'options' => [
                        'Residential',
                        'Commercial',
                        'Renovation',
                    ],
                ],
                [
                    'label' => 'Location',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Target budget',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Notes',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create projects',
            'module' => 'Day 3–5',
            'links' => [
                'project-detail',
                'boq',
                'quotation-preview',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'project-detail' => [
            'id' => 'project-detail',
            'group' => 'Sales',
            'title' => 'Project workspace',
            'description' => 'Project details, source quotation and retained commercial history.',
            'kind' => 'detail',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Project name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Project type',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Location',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Remarks',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'tabs' => [
                'Overview',
                'BOQ',
                'Quotations',
                'Documents',
                'Activity',
            ],
            'links' => [
                'boq',
                'quotations',
                'documents',
            ],
            'section' => 'Project details',
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'documents' => [
            'id' => 'documents',
            'group' => 'Sales',
            'title' => 'Client documents',
            'description' => 'Organize private client and project documents with categories and remarks.',
            'kind' => 'table',
            'columns' => [
                'Document',
                'Category',
                'Project',
                'Uploaded',
                'Scan status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Document title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Category',
                    'type' => 'select',
                    'options' => [
                        'Drawing',
                        'Agreement',
                        'Site photo',
                        'Specification',
                        'Other',
                    ],
                ],
                [
                    'label' => 'Project',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'File',
                    'type' => 'file',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Remarks',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create client documents',
            'module' => 'Day 3–5',
            'primary' => false,
            'statuses' => [
                'Quarantined',
                'Scanning',
                'Available',
                'Rejected',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'sections' => [

            ],
        ],
        'boq' => [
            'id' => 'boq',
            'group' => 'Costing & quotations',
            'title' => 'BOQ Builder',
            'description' => 'Build a lead-owned scope, organize rooms and review your quotation costs.',
            'kind' => 'boq',
            'columns' => [
                'Item / specification',
                'Unit',
                'Quantity',
                'Material',
                'Labour',
                'Markup',
                'Amount',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Room name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Work group',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Item name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Specification',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Unit',
                    'type' => 'select',
                    'options' => [
                        'sq ft',
                        'sq m',
                        'running ft',
                        'number',
                        'set',
                    ],
                ],
                [
                    'label' => 'Quantity',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Material rate',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Labour rate',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create boq builder',
            'module' => 'Day 3–5',
            'kpis' => [
                'Quoted project value',
                'Direct execution cost',
                'Gross item margin',
                'Included BOQ items',
            ],
            'links' => [
                'measurements',
                'work-groups',
                'catalogue',
                'quotations',
            ],
            'tabs' => [
                'All rooms',
                'Room scope',
                'Cost breakdown',
            ],
            'primary' => true,
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'measurements' => [
            'id' => 'measurements',
            'group' => 'Costing & quotations',
            'title' => 'Measurement & takeoff',
            'description' => 'Review typed measurements, multiple rows, wastage and billable quantity.',
            'kind' => 'measurement',
            'columns' => [
                'Description',
                'Length',
                'Width',
                'Height',
                'Count',
                'Quantity',
            ],
            'fields' => [
                [
                    'label' => 'Measurement method',
                    'type' => 'select',
                    'options' => [
                        'Manual',
                        'L × W',
                        'L × H',
                        'Length',
                        'L × W × H',
                    ],
                ],
                [
                    'label' => 'Length',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Width',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Height',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Count',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Multiplier',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Wastage (%)',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Billable wastage',
                    'type' => 'checkbox',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'boq',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'work-groups' => [
            'id' => 'work-groups',
            'group' => 'Costing & quotations',
            'title' => 'Work groups',
            'description' => 'Organize nested work packages and apply reusable work templates.',
            'kind' => 'table',
            'columns' => [
                'Group',
                'Room / parent',
                'Items',
                'Included',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Group name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Room',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Parent group',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create work groups',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'boq',
                'templates',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'quotations' => [
            'id' => 'quotations',
            'group' => 'Costing & quotations',
            'title' => 'Quotations',
            'description' => 'Review lead-owned quotations, approvals and retained versions.',
            'kind' => 'table',
            'columns' => [
                'Quotation',
                'Lead / client',
                'Project',
                'Date',
                'Amount',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Quotation title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Lead',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Source BOQ version',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Valid until',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Notes',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create quotations',
            'module' => 'Day 3–5',
            'statuses' => [
                'Draft',
                'Sent',
                'Accepted',
                'Finalized',
                'Rejected',
                'Revised',
            ],
            'links' => [
                'quotation-preview',
                'boq',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'quotation-preview' => [
            'id' => 'quotation-preview',
            'group' => 'Costing & quotations',
            'title' => 'Client Quotation',
            'description' => 'Review the commercial document before saving, sending or final approval.',
            'kind' => 'quotation',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Company name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Company address',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Client / lead',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Quotation reference',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Quotation date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Valid until',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'tabs' => [
                'PDF quotation',
                'Email view',
                'WhatsApp view',
            ],
            'links' => [
                'quotations',
            ],
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'revisions' => [
            'id' => 'revisions',
            'group' => 'Costing & quotations',
            'title' => 'Revision History',
            'description' => 'Retained BOQ and quotation snapshots for the selected work.',
            'kind' => 'table',
            'columns' => [
                'Version',
                'Document',
                'Created',
                'Created by',
                'Status',
                'Actions',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'boq',
                'quotations',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'catalogue' => [
            'id' => 'catalogue',
            'group' => 'Costing & quotations',
            'title' => 'Rate Catalogue',
            'description' => 'Reusable finishes, fixtures, joinery and service rates ready for any room.',
            'kind' => 'table',
            'columns' => [
                'Code',
                'Item / specification',
                'Category',
                'Subcategory',
                'Unit',
                'Material',
                'Labour',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Code',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Item name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Specification',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Category',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Subcategory',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Unit',
                    'type' => 'select',
                    'options' => [
                        'sq ft',
                        'sq m',
                        'running ft',
                        'number',
                        'set',
                    ],
                ],
                [
                    'label' => 'Material rate',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Labour rate',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Markup (%)',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create catalogue item',
            'module' => 'Day 3–5',
            'links' => [
                'taxonomy',
                'boq',
            ],
            'filter' => 'category',
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'forms' => [
            'id' => 'forms',
            'group' => 'Forms & Widgets',
            'title' => 'Lead Forms',
            'description' => 'Create and manage enquiry widgets with normal shareable widget URLs.',
            'kind' => 'table',
            'columns' => [
                'Form name',
                'Status',
                'Fields',
                'Leads',
                'Widget URL',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Form title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Allowed website origin',
                    'type' => 'url',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Consent text',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create lead form',
            'module' => 'Day 3–5',
            'links' => [
                'form-builder',
                'widget-studio',
                'questionnaires',
            ],
            'statuses' => [
                'Draft',
                'Published',
                'Archived',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'form-builder' => [
            'id' => 'form-builder',
            'group' => 'Forms & Widgets',
            'title' => 'Lead Form Builder',
            'description' => 'Compose an enquiry form and review its published field schema.',
            'kind' => 'builder',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Form title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Success message',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Allowed origin',
                    'type' => 'url',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Consent required',
                    'type' => 'checkbox',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'forms',
                'widget-studio',
            ],
            'builder' => 'enquiry',
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'questionnaires' => [
            'id' => 'questionnaires',
            'group' => 'Forms & Widgets',
            'title' => 'Call Questionnaires',
            'description' => 'Create reusable interior requirement forms, separate from public enquiry forms.',
            'kind' => 'templates',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Questionnaire title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Outcome category',
                    'type' => 'select',
                    'options' => [
                        'Interested',
                        'Call back',
                        'Site visit',
                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create questionnaire',
            'module' => 'Day 3–5',
            'links' => [
                'questionnaire-builder',
            ],
            'templates' => [
                'High-interest interior requirements',
                'Initial discovery',
                'Site visit requirements',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'questionnaire-builder' => [
            'id' => 'questionnaire-builder',
            'group' => 'Forms & Widgets',
            'title' => 'Questionnaire builder',
            'description' => 'Customize ordered questions, answer types and required fields.',
            'kind' => 'builder',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Questionnaire title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Outcome category',
                    'type' => 'select',
                    'options' => [
                        'Interested',
                        'Call back',
                        'Site visit',
                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'questionnaires',
            ],
            'builder' => 'questionnaire',
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'widget-studio' => [
            'id' => 'widget-studio',
            'group' => 'Forms & Widgets',
            'title' => 'Popup Form Designs',
            'description' => 'Style your enquiry forms and see appearance changes instantly.',
            'kind' => 'studio',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Form',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Layout',
                    'type' => 'select',
                    'options' => [
                        'Inline',
                        'Popup',
                        'Slide-in',
                    ],
                ],
                [
                    'label' => 'Accent',
                    'type' => 'color',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Heading',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Button label',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'links' => [
                'forms',
                'form-builder',
            ],
            'tabs' => [
                'Desktop',
                'Mobile',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'project-settings' => [
            'id' => 'project-settings',
            'group' => 'Studio Settings',
            'title' => 'Workspace Defaults',
            'description' => 'Manage project details, quotation pricing and company information.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'tabs' => [
                'Project details',
                'Project types',
                'Pricing & taxes',
                'Company details',
                'Export & backup',
            ],
            'sections' => [
                [
                    'title' => 'Project & client information',
                    'fields' => [
                        [
                            'label' => 'Project name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Client',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Project type',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Project location',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Target budget',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Pricing & taxes',
                    'fields' => [
                        [
                            'label' => 'GST (%)',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Discount (%)',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Additional charges',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Company / quotation details',
                    'fields' => [
                        [
                            'label' => 'Company name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'GSTIN',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Email',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Phone',
                            'type' => 'tel',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Address',
                            'type' => 'textarea',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'lead-statuses' => [
            'id' => 'lead-statuses',
            'group' => 'Studio Settings',
            'title' => 'Lead Statuses',
            'description' => 'Define enquiry stages and preserve status transition history.',
            'kind' => 'table',
            'columns' => [
                'Status name',
                'Meaning',
                'Order',
                'Active',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Status name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Display color',
                    'type' => 'color',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Display order',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create lead statuses',
            'module' => 'Day 3–5',
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'taxonomy' => [
            'id' => 'taxonomy',
            'group' => 'Costing & quotations',
            'title' => 'Categories & subcategories',
            'description' => 'Organize work categories, trades and dependent subcategories.',
            'kind' => 'table',
            'columns' => [
                'Category',
                'Subcategory',
                'Trade',
                'Items',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Category name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Parent category',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Trade',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create categories & subcategories',
            'module' => 'Day 3–5',
            'filter' => 'category',
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'templates' => [
            'id' => 'templates',
            'group' => 'Costing & quotations',
            'title' => 'BOQ Templates',
            'description' => 'One library for complete projects, reusable rooms and individual work packages.',
            'kind' => 'templates',
            'columns' => [
                'Template',
                'Type',
                'Rooms / scope',
                'Groups',
                'Items',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Template name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Template type',
                    'type' => 'select',
                    'options' => [
                        'Project',
                        'Room',
                        'Work group',
                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create boq templates',
            'module' => 'Day 3–5',
            'tabs' => [
                'All',
                'Project',
                'Room',
                'Work group',
            ],
            'links' => [
                'template-editor',
            ],
            'templates' => [
                'Project templates',
                'Room templates',
                'Work templates',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'template-editor' => [
            'id' => 'template-editor',
            'group' => 'Costing & quotations',
            'title' => 'BOQ template editor',
            'description' => 'Define rooms, work groups and item scope without changing existing project copies.',
            'kind' => 'boq',
            'columns' => [
                'Room',
                'Group',
                'Item',
                'Unit',
                'Quantity',
                'Rate',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Template name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Template type',
                    'type' => 'select',
                    'options' => [
                        'Project',
                        'Room',
                        'Work group',
                    ],
                ],
                [
                    'label' => 'Description',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create boq template editor',
            'module' => 'Day 3–5',
            'primary' => false,
            'links' => [
                'templates',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'branding' => [
            'id' => 'branding',
            'group' => 'Studio Settings',
            'title' => 'Theme & Appearance',
            'description' => 'Manage workspace identity, typography and shared widget defaults.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'sections' => [
                [
                    'title' => 'Brand identity',
                    'fields' => [
                        [
                            'label' => 'Business / studio name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Admin font',
                            'type' => 'select',
                            'options' => [
                                'Outfit',
                            ],
                        ],
                        [
                            'label' => 'Admin accent',
                            'type' => 'color',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Shared widget defaults',
                    'fields' => [
                        [
                            'label' => 'Default layout',
                            'type' => 'select',
                            'options' => [
                                'Inline',
                                'Popup',
                                'Slide-in',
                            ],
                        ],
                        [
                            'label' => 'Default font',
                            'type' => 'select',
                            'options' => [
                                'Outfit',
                            ],
                        ],
                        [
                            'label' => 'Widget accent',
                            'type' => 'color',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'links' => [
                'widget-studio',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'marketing' => [
            'id' => 'marketing',
            'group' => 'Settings',
            'title' => 'Meta & widget integrations',
            'description' => 'Connect a Meta Page, discover Instant Forms and choose the forms to synchronize.',
            'kind' => 'marketing',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Meta Page',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Selected Instant Form IDs',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Dataset / Pixel ID',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Website origin',
                    'type' => 'url',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'sections' => [
                [
                    'title' => 'Meta Page connection',
                    'fields' => [
                        [
                            'label' => 'Page ID',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Page name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Instant Form synchronization',
                    'fields' => [
                        [
                            'label' => 'Selected Form IDs',
                            'type' => 'textarea',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Import duplicate policy',
                            'type' => 'select',
                            'options' => [
                                'External lead ID',
                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Pixel & Conversions API',
                    'fields' => [
                        [
                            'label' => 'Dataset / Pixel ID',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Consent required',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'links' => [
                'forms',
            ],
            'primary' => false,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'insights' => [
            'id' => 'insights',
            'group' => 'Sales',
            'title' => 'Cost reports',
            'description' => 'Review cost composition across categories, rooms and quotation versions.',
            'kind' => 'dashboard',
            'columns' => [
                'Category',
                'Material',
                'Labour',
                'Markup',
                'Total',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'kpis' => [
                'Material cost',
                'Labour cost',
                'Quoted value',
                'Margin',
            ],
            'section' => 'Category breakdown',
            'links' => [
                'boq',
            ],
            'primary' => true,
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'email-settings' => [
            'id' => 'email-settings',
            'group' => 'Settings',
            'title' => 'SMTP & Transactional Email',
            'description' => 'Workspace sender identity and platform-approved delivery preferences.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'sections' => [
                [
                    'title' => 'Sender identity',
                    'fields' => [
                        [
                            'label' => 'From name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'From email',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Reply-to email',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Delivery preferences',
                    'fields' => [
                        [
                            'label' => 'Notification category',
                            'type' => 'select',
                            'options' => [
                                'Leads',
                                'Quotations',
                                'Account',
                            ],
                        ],
                        [
                            'label' => 'Daily digest',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => false,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'captcha-settings' => [
            'id' => 'captcha-settings',
            'group' => 'Settings',
            'title' => 'reCAPTCHA & Security',
            'description' => 'Review platform-approved bot protection for public forms.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 3–5',
            'sections' => [
                [
                    'title' => 'Bot protection',
                    'fields' => [
                        [
                            'label' => 'Provider',
                            'type' => 'select',
                            'options' => [
                                'Cloudflare Turnstile',
                                'Google reCAPTCHA',
                            ],
                        ],
                        [
                            'label' => 'Public site key',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Protect enquiry forms',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Security checklist',
                    'fields' => [
                        [
                            'label' => 'Form rate limits',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Duplicate protection',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Tenant isolation',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => false,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'help' => [
            'id' => 'help',
            'group' => 'Support & Updates',
            'title' => 'Knowledge Base',
            'description' => 'Find workflow guidance or contact the support team.',
            'kind' => 'help',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Subject',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Priority',
                    'type' => 'select',
                    'options' => [
                        'Low',
                        'Normal',
                        'High',
                    ],
                ],
                [
                    'label' => 'Message',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'links' => [
                'tickets',
            ],
            'sections' => [
                [
                    'title' => 'Getting started',
                    'fields' => [
                        [
                            'label' => 'Company access',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Lead-first workflow',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'BOQ & quotations',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Account & security',
                    'fields' => [
                        [
                            'label' => 'Email verification',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Authenticator setup',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Workspace membership',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'tickets' => [
            'id' => 'tickets',
            'group' => 'Support & Updates',
            'title' => 'Support Tickets',
            'description' => 'Your company’s conversations with platform support.',
            'kind' => 'table',
            'columns' => [
                'Ticket',
                'Subject',
                'Priority',
                'Status',
                'Updated',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Subject',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Priority',
                    'type' => 'select',
                    'options' => [
                        'Low',
                        'Normal',
                        'High',
                    ],
                ],
                [
                    'label' => 'Message',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create ticket',
            'module' => 'Day 3–5',
            'links' => [
                'ticket-detail',
            ],
            'statuses' => [
                'Open',
                'In progress',
                'Closed',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'ticket-detail' => [
            'id' => 'ticket-detail',
            'group' => 'Support & Updates',
            'title' => 'Support conversation',
            'description' => 'Read the shared conversation and follow the ticket status.',
            'kind' => 'conversation',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Reply',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 3–5',
            'primary' => false,
            'tabs' => [
                'Conversation',
                'Activity',
            ],
            'links' => [
                'tickets',
            ],
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
    ],
    'platform' => [
        'dashboard' => [
            'id' => 'dashboard',
            'group' => 'Overview',
            'title' => 'Platform overview',
            'description' => 'Manage your BOQ SaaS customers, subscription revenue and platform operations.',
            'kind' => 'dashboard',
            'columns' => [
                'Company / owner',
                'Workspace',
                'Email',
                'Plan',
                'Status',
                'Renewal / expiry',
                'Actions',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'kpis' => [
                'Total companies',
                'Monthly recurring revenue',
                'Payments received',
                'Outstanding',
            ],
            'section' => 'Customer workspaces',
            'links' => [
                'companies',
                'work',
            ],
            'primary' => true,
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'work' => [
            'id' => 'work',
            'group' => 'Overview',
            'title' => 'Renewals & work',
            'description' => 'Track upcoming renewals, trial expiries and workspace access reviews.',
            'kind' => 'dashboard',
            'columns' => [
                'Company',
                'Plan',
                'Cycle',
                'Renewal date',
                'Status',
                'Actions',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'kpis' => [
                'Due today',
                'Within 7 days',
                'Trial expiries',
                'Past due',
            ],
            'section' => 'Renewal work queue',
            'tabs' => [
                'Today',
                'Upcoming',
                'Overdue',
                'All',
            ],
            'primary' => true,
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'companies' => [
            'id' => 'companies',
            'group' => 'Customers',
            'title' => 'Companies',
            'description' => 'Manage customer workspaces, owner access and subscription status.',
            'kind' => 'table',
            'columns' => [
                'Company / owner',
                'Workspace',
                'Email',
                'Plan',
                'Status',
                'Renewal / expiry',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Company name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Owner name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Owner email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Phone',
                    'type' => 'tel',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'City',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Workspace slug',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Plan',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Billing cycle',
                    'type' => 'select',
                    'options' => [
                        'Monthly',
                        'Yearly',
                    ],
                ],
            ],
            'action' => 'Add company',
            'module' => 'Day 2–5',
            'links' => [
                'company-detail',
            ],
            'statuses' => [
                'Trial',
                'Active',
                'Suspended',
                'Expired',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'company-detail' => [
            'id' => 'company-detail',
            'group' => 'Customers',
            'title' => 'Company workspace',
            'description' => 'Review company profile, access, subscription and private documents.',
            'kind' => 'detail',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Company name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Owner name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Owner email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Phone',
                    'type' => 'tel',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'City',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 2–5',
            'primary' => false,
            'tabs' => [
                'Overview',
                'Documents',
                'Access',
                'Subscription',
                'Billing',
                'Support',
                'Activity',
            ],
            'links' => [
                'company-documents',
                'access',
                'subscriptions',
                'invoices',
                'tickets',
            ],
            'section' => 'Company overview',
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'company-documents' => [
            'id' => 'company-documents',
            'group' => 'Customers',
            'title' => 'Company documents',
            'description' => 'Private workspace documents, validation status and access history.',
            'kind' => 'table',
            'columns' => [
                'Document',
                'Category',
                'Uploaded',
                'Scan status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Document title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Category',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'File',
                    'type' => 'file',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Remarks',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create company documents',
            'module' => 'Day 2–5',
            'primary' => false,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'access' => [
            'id' => 'access',
            'group' => 'Customers',
            'title' => 'Workspace access',
            'description' => 'Invite the company owner or revoke membership using secure account setup.',
            'kind' => 'table',
            'columns' => [
                'Member',
                'Email',
                'Role',
                'Status',
                'Last seen',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Full name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Role',
                    'type' => 'select',
                    'options' => [
                        'Owner',
                        'Manager',
                        'Estimator',
                        'Sales',
                        'Viewer',
                    ],
                ],
            ],
            'action' => 'Create workspace access',
            'module' => 'Day 2–5',
            'primary' => false,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'subscriptions' => [
            'id' => 'subscriptions',
            'group' => 'Customers',
            'title' => 'Subscriptions',
            'description' => 'Manage plan versions, billing cycles and workspace access periods.',
            'kind' => 'table',
            'columns' => [
                'Company',
                'Plan / version',
                'Cycle',
                'Amount',
                'Start',
                'End',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Company',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Plan / version',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Billing cycle',
                    'type' => 'select',
                    'options' => [
                        'Monthly',
                        'Yearly',
                    ],
                ],
                [
                    'label' => 'Trial days',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Start date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'End date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create subscriptions',
            'module' => 'Day 2–5',
            'statuses' => [
                'Trial',
                'Active',
                'Grace',
                'Expired',
                'Suspended',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'sections' => [

            ],
        ],
        'invoices' => [
            'id' => 'invoices',
            'group' => 'Finance',
            'title' => 'SaaS invoices',
            'description' => 'Review platform subscription invoices and their settlement status.',
            'kind' => 'table',
            'columns' => [
                'Invoice',
                'Company',
                'Date',
                'Due date',
                'Amount',
                'Paid',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Company',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Subscription',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Invoice date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Due date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create saas invoices',
            'module' => 'Day 2–5',
            'links' => [
                'invoice-detail',
            ],
            'statuses' => [
                'Draft',
                'Issued',
                'Unpaid',
                'Partial',
                'Paid',
                'Overdue',
                'Cancelled',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'invoice-detail' => [
            'id' => 'invoice-detail',
            'group' => 'Finance',
            'title' => 'Subscription invoice',
            'description' => 'Review the subscription invoice and immutable party and tax snapshot.',
            'kind' => 'quotation',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Company',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Invoice reference',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Invoice date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Due date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 2–5',
            'primary' => false,
            'tabs' => [
                'Invoice',
                'Payments',
                'Activity',
            ],
            'links' => [
                'invoices',
                'payments',
            ],
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'payments' => [
            'id' => 'payments',
            'group' => 'Finance',
            'title' => 'Payments',
            'description' => 'Review captured subscription payments, refunds and reconciliation.',
            'kind' => 'table',
            'columns' => [
                'Payment',
                'Company',
                'Invoice',
                'Date',
                'Method',
                'Reference',
                'Amount',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Invoice',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Amount',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Payment date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Method',
                    'type' => 'select',
                    'options' => [
                        'UPI',
                        'Bank transfer',
                        'Card',
                    ],
                ],
                [
                    'label' => 'Provider reference',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create payments',
            'module' => 'Day 2–5',
            'links' => [
                'refunds',
            ],
            'statuses' => [
                'Captured',
                'Pending',
                'Failed',
                'Refunded',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'refunds' => [
            'id' => 'refunds',
            'group' => 'Finance',
            'title' => 'Refund review',
            'description' => 'Review bounded refunds and their approval and provider states.',
            'kind' => 'table',
            'columns' => [
                'Refund',
                'Payment',
                'Company',
                'Amount',
                'Requested',
                'Approval',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Payment reference',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Amount',
                    'type' => 'number',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Reason',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create refund review',
            'module' => 'Day 2–5',
            'primary' => false,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'reports' => [
            'id' => 'reports',
            'group' => 'Finance',
            'title' => 'Reports',
            'description' => 'Subscription revenue, outstanding balances and reconciliation summaries.',
            'kind' => 'dashboard',
            'columns' => [
                'Period',
                'Invoiced',
                'Received',
                'Refunded',
                'Outstanding',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'kpis' => [
                'Subscription revenue',
                'Payments received',
                'Refunded',
                'Outstanding',
            ],
            'section' => 'Finance summary',
            'tabs' => [
                'This month',
                'Last month',
                'This year',
                'Custom',
            ],
            'primary' => true,
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'tickets' => [
            'id' => 'tickets',
            'group' => 'Operations',
            'title' => 'Support tickets',
            'description' => 'Manage company questions, assignment and shared conversations.',
            'kind' => 'table',
            'columns' => [
                'Ticket',
                'Company',
                'Subject',
                'Priority',
                'Status',
                'Assigned to',
                'Updated',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Company',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Subject',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Priority',
                    'type' => 'select',
                    'options' => [
                        'Low',
                        'Normal',
                        'High',
                    ],
                ],
                [
                    'label' => 'Message',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create ticket',
            'module' => 'Day 2–5',
            'links' => [
                'ticket-detail',
            ],
            'statuses' => [
                'Open',
                'In progress',
                'Closed',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'sections' => [

            ],
        ],
        'ticket-detail' => [
            'id' => 'ticket-detail',
            'group' => 'Operations',
            'title' => 'Support conversation',
            'description' => 'Reply to the company, manage assignment and retain the conversation history.',
            'kind' => 'conversation',
            'columns' => [

            ],
            'fields' => [
                [
                    'label' => 'Reply',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Internal note',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Assignee',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Priority',
                    'type' => 'select',
                    'options' => [
                        'Low',
                        'Normal',
                        'High',
                    ],
                ],
            ],
            'action' => '',
            'module' => 'Day 2–5',
            'primary' => false,
            'tabs' => [
                'Conversation',
                'Internal notes',
                'Activity',
            ],
            'links' => [
                'tickets',
            ],
            'kpis' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'announcements' => [
            'id' => 'announcements',
            'group' => 'Operations',
            'title' => 'Announcements',
            'description' => 'Publish targeted platform updates with explicit visibility and expiry.',
            'kind' => 'table',
            'columns' => [
                'Title',
                'Audience',
                'Publish date',
                'Expiry',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Title',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Message',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Audience',
                    'type' => 'select',
                    'options' => [
                        'All companies',
                        'Selected companies',
                    ],
                ],
                [
                    'label' => 'Publish date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Expiry date',
                    'type' => 'date',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create announcements',
            'module' => 'Day 2–5',
            'statuses' => [
                'Draft',
                'Published',
                'Expired',
                'Archived',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'sections' => [

            ],
        ],
        'staff' => [
            'id' => 'staff',
            'group' => 'Operations',
            'title' => 'Team & roles',
            'description' => 'Invite platform staff and manage least-privilege access.',
            'kind' => 'table',
            'columns' => [
                'Name',
                'Email',
                'Role',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Full name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Email',
                    'type' => 'email',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Role',
                    'type' => 'select',
                    'options' => [
                        'Support',
                        'Finance',
                        'Operations',
                    ],
                ],
            ],
            'action' => 'Create team invitation',
            'module' => 'Day 2–5',
            'statuses' => [
                'Invited',
                'Active',
                'Revoked',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'sections' => [

            ],
        ],
        'logs' => [
            'id' => 'logs',
            'group' => 'Operations',
            'title' => 'Audit logs',
            'description' => 'Review redacted, append-only platform changes and sensitive access events.',
            'kind' => 'table',
            'columns' => [
                'Date / time',
                'Actor',
                'Action',
                'Target',
                'Request reference',
                'Actions',
            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'statuses' => [
                'All actions',
                'Created',
                'Updated',
                'Access revoked',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'sections' => [

            ],
        ],
        'general' => [
            'id' => 'general',
            'group' => 'Platform settings',
            'title' => 'General settings',
            'description' => 'Control platform identity, trial defaults and access policies.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [
                [
                    'title' => 'Platform identity',
                    'fields' => [
                        [
                            'label' => 'Platform name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Support email',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Application URL',
                            'type' => 'url',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Currency',
                            'type' => 'select',
                            'options' => [
                                'INR',
                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Access defaults',
                    'fields' => [
                        [
                            'label' => 'Default trial (days)',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Grace period (days)',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Allow company registration',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Maintenance mode',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'smtp' => [
            'id' => 'smtp',
            'group' => 'Platform settings',
            'title' => 'SMTP & email',
            'description' => 'One centralized email service for all customer workspaces.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [
                [
                    'title' => 'Mail server configuration',
                    'fields' => [
                        [
                            'label' => 'Provider',
                            'type' => 'select',
                            'options' => [
                                'Custom SMTP',
                                'Amazon SES',
                                'Mailgun',
                                'Brevo',
                                'Postmark',
                            ],
                        ],
                        [
                            'label' => 'SMTP host',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Port',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Encryption',
                            'type' => 'select',
                            'options' => [
                                'TLS',
                                'SSL',
                            ],
                        ],
                        [
                            'label' => 'Username',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Password / API key',
                            'type' => 'password',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'From email',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Sender name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Reply-to email',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Email service controls',
                    'fields' => [
                        [
                            'label' => 'Queue email',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Emails per minute',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Test recipient',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'email-templates' => [
            'id' => 'email-templates',
            'group' => 'Platform settings',
            'title' => 'Email templates',
            'description' => 'Configure onboarding, renewal and account notification messages.',
            'kind' => 'table',
            'columns' => [
                'Template',
                'Subject',
                'Updated',
                'Status',
                'Actions',
            ],
            'fields' => [
                [
                    'label' => 'Template name',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Subject',
                    'type' => 'text',
                    'options' => [

                    ],
                ],
                [
                    'label' => 'Message body',
                    'type' => 'textarea',
                    'options' => [

                    ],
                ],
            ],
            'action' => 'Create email templates',
            'module' => 'Day 2–5',
            'links' => [
                'email-editor',
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
            'sections' => [

            ],
        ],
        'email-editor' => [
            'id' => 'email-editor',
            'group' => 'Platform settings',
            'title' => 'Email template editor',
            'description' => 'Review message content and allowed template variables.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'primary' => false,
            'sections' => [
                [
                    'title' => 'Message content',
                    'fields' => [
                        [
                            'label' => 'Template name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Subject',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Message body',
                            'type' => 'textarea',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Preview',
                    'fields' => [
                        [
                            'label' => 'Preview recipient',
                            'type' => 'email',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'links' => [
                'email-templates',
            ],
            'kpis' => [

            ],
            'tabs' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'captcha' => [
            'id' => 'captcha',
            'group' => 'Platform settings',
            'title' => 'CAPTCHA & security',
            'description' => 'Centralized bot protection, authentication and security policies.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [
                [
                    'title' => 'CAPTCHA configuration',
                    'fields' => [
                        [
                            'label' => 'Provider',
                            'type' => 'select',
                            'options' => [
                                'Google reCAPTCHA v3',
                                'Google reCAPTCHA v2',
                                'Cloudflare Turnstile',
                            ],
                        ],
                        [
                            'label' => 'Public site key',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Secret key',
                            'type' => 'password',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Score threshold',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Protect login',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Protect public forms',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Authentication policies',
                    'fields' => [
                        [
                            'label' => 'Failed login attempts',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Session timeout (minutes)',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Verify email address',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Audit sensitive events',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'tax' => [
            'id' => 'tax',
            'group' => 'Platform settings',
            'title' => 'GST on plans',
            'description' => 'The GST companies pay on their plan, and what tax invoices print.',
            'kind' => 'settings',
            'columns' => [],
            'fields' => [],
            'action' => '',
            'module' => 'Billing',
            'sections' => [],
            'primary' => true,
            'kpis' => [],
            'tabs' => [],
            'links' => [],
            'statuses' => [],
        ],
        'over-limit' => [
            'id' => 'over-limit',
            'group' => 'Platform settings',
            'title' => 'Data without a plan',
            'description' => 'Companies without a paid plan that keep more than the Free plan allows.',
            'kind' => 'settings',
            'columns' => [],
            'fields' => [],
            'action' => '',
            'module' => 'Billing',
            'sections' => [],
            'primary' => true,
            'kpis' => [],
            'tabs' => [],
            'links' => [],
            'statuses' => [],
        ],
        'gateway' => [
            'id' => 'gateway',
            'group' => 'Platform settings',
            'title' => 'Payment gateway',
            'description' => 'Configure subscription payment credentials and webhook preferences.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [
                [
                    'title' => 'Gateway settings',
                    'fields' => [
                        [
                            'label' => 'Provider',
                            'type' => 'select',
                            'options' => [
                                'Razorpay',
                            ],
                        ],
                        [
                            'label' => 'Environment',
                            'type' => 'select',
                            'options' => [
                                'Test',
                                'Live',
                            ],
                        ],
                        [
                            'label' => 'Public key / key ID',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Secret key',
                            'type' => 'password',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Webhook endpoint',
                            'type' => 'url',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Webhook secret',
                            'type' => 'password',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'cron' => [
            'id' => 'cron',
            'group' => 'Platform settings',
            'title' => 'Cron & background jobs',
            'description' => 'See whether the server runs scheduled work, what is waiting, and how to connect it.',
            'kind' => 'settings',
            'columns' => [],
            'fields' => [],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [],
            'primary' => true,
            'kpis' => [],
            'tabs' => [],
            'links' => [],
            'statuses' => [],
        ],
        'backup' => [
            'id' => 'backup',
            'group' => 'Platform settings',
            'title' => 'Backup & restore',
            'description' => 'Review backup retention, recovery policies and restore evidence.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [
                [
                    'title' => 'Backup policy',
                    'fields' => [
                        [
                            'label' => 'Frequency',
                            'type' => 'select',
                            'options' => [
                                'Daily',
                                'Weekly',
                                'Monthly',
                            ],
                        ],
                        [
                            'label' => 'Retention (days)',
                            'type' => 'number',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Automatic backups',
                            'type' => 'checkbox',
                            'options' => [

                            ],
                        ],
                    ],
                ],
                [
                    'title' => 'Restore verification',
                    'fields' => [
                        [
                            'label' => 'Last verified backup',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Restore target',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Verification date',
                            'type' => 'date',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'branding' => [
            'id' => 'branding',
            'group' => 'Platform settings',
            'title' => 'Branding & legal',
            'description' => 'Manage platform identity and customer-facing legal links.',
            'kind' => 'settings',
            'columns' => [

            ],
            'fields' => [

            ],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [
                [
                    'title' => 'Platform branding',
                    'fields' => [
                        [
                            'label' => 'Product name',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Tagline',
                            'type' => 'text',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Support URL',
                            'type' => 'url',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Terms of service URL',
                            'type' => 'url',
                            'options' => [

                            ],
                        ],
                        [
                            'label' => 'Privacy policy URL',
                            'type' => 'url',
                            'options' => [

                            ],
                        ],
                    ],
                ],
            ],
            'primary' => true,
            'kpis' => [

            ],
            'tabs' => [

            ],
            'links' => [

            ],
            'statuses' => [
                'Draft',
                'Active',
                'Archived',
            ],
        ],
        'website' => [
            'id' => 'website',
            'group' => 'Platform settings',
            'title' => 'Website & landing',
            'description' => 'Customize your public landing page content, colors, and sections.',
            'kind' => 'settings',
            'columns' => [],
            'fields' => [],
            'action' => '',
            'module' => 'Day 2–5',
            'sections' => [],
            'primary' => true,
            'kpis' => [],
            'tabs' => [],
            'links' => [],
            'statuses' => [],
        ],
    ],
];
