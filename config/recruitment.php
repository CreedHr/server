<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Enterprise recruitment permissions map to legacy module permissions
    |--------------------------------------------------------------------------
    */
    'permission_aliases' => [
        'recruitment.view' => [
            'manage-candidates',
            'view-candidates',
            'manage-job-requisitions',
            'view-job-requisitions',
            'manage-job-postings',
            'view-job-postings',
        ],
        'recruitment.create' => [
            'create-candidates',
            'create-job-requisitions',
            'create-job-postings',
        ],
        'recruitment.edit' => [
            'edit-candidates',
            'edit-job-requisitions',
            'edit-job-postings',
            'edit-interviews',
            'edit-offers',
        ],
        'recruitment.delete' => [
            'delete-candidates',
            'delete-job-requisitions',
            'delete-job-postings',
            'delete-interviews',
            'delete-offers',
        ],
        'recruitment.manage_pipeline' => [
            'manage-candidates',
            'edit-candidates',
        ],
        'recruitment.schedule_interview' => [
            'manage-interviews',
            'create-interviews',
            'edit-interviews',
        ],
        'recruitment.manage_offer' => [
            'manage-offers',
            'create-offers',
            'edit-offers',
            'approve-offers',
        ],
        'recruitment.analytics' => [
            'manage-candidates',
            'manage-job-postings',
            'manage-offers',
        ],
        'recruitment.vendor_management' => [
            'manage-candidates',
            'manage-candidate-sources',
        ],
        'recruitment.manage_campus' => [
            'manage-candidates',
            'manage-job-postings',
        ],
        'recruitment.convert_employee' => [
            'manage-candidates',
            'create-employees',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Notification events & channels
    |--------------------------------------------------------------------------
    */
    'notifications' => [
        'channels' => ['mail'],
        'interview_reminder_hours' => 24,
        'blocked_email_domains' => ['@test.local', '@example.com', '@example.org', '@localhost'],
        'events' => [
            'application.submitted' => [
                'candidate' => true,
                'hr' => true,
            ],
            'application.stage_changed' => [
                'candidate' => true,
            ],
            'application.rejected' => [
                'candidate' => true,
            ],
            'requisition.submitted' => [
                'hr' => true,
            ],
            'requisition.approved' => [
                'hr' => true,
            ],
            'requisition.rejected' => [
                'hr' => true,
            ],
            'interview.scheduled' => [
                'candidate' => true,
                'interviewers' => true,
            ],
            'interview.rescheduled' => [
                'candidate' => true,
                'interviewers' => true,
            ],
            'interview.reminder' => [
                'candidate' => true,
                'interviewers' => true,
            ],
            'offer.submitted' => [
                'hr' => true,
            ],
            'offer.released' => [
                'candidate' => true,
            ],
            'offer.response' => [
                'hr' => true,
            ],
        ],
    ],
];
