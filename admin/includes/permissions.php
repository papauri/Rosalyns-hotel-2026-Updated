<?php

/**
 * User Permissions Helper
 * Comprehensive Role-based Access Control (RBAC) for the admin panel
 *
 * Features:
 * - Multiple roles with customizable permissions
 * - Granular permission control
 * - Permission groups for easier management
 * - Activity logging
 * - Role templates
 *
 * @version 2.0.0
 */

// ============================================
// ROLE DEFINITIONS
// ============================================

/**
 * Get all available roles with their metadata
 */
function getAllRoles()
{
    return [
        'admin' => [
            'label' => 'Administrator',
            'description' => 'Full access to all features and settings',
            'icon' => 'fa-crown',
            'color' => '#d4a843',
            'level' => 100,
            'is_system' => true, // Cannot be deleted
            'permissions' => null // null = all permissions
        ],
        'manager' => [
            'label' => 'Manager',
            'description' => 'Manage operations, bookings, and staff activities',
            'icon' => 'fa-user-tie',
            'color' => '#17a2b8',
            'level' => 75,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'bookings',
                'calendar',
                'blocked_dates',
                'rooms',
                'room_maintenance',
                'housekeeping',
                'gallery',
                'media_management',
                'media_create',
                'media_edit',
                'conference',
                'conference_rooms',
                'conference_financials',
                'gym',
                'gym_packages',
                'gym_financials',
                'gym_checkin',
                'gym_reports',
                'gym_logs',
                'menu',
                'events',
                'events_bookings',
                'events_financials',
                'reviews',
                'contact',
                'accounting',
                'payments',
                'receipts',
                // edit_templates removed (owner 2026-11-11): administrators only, same tier as bank details.
                'invoices',
                'payment_add',
                'refund_payment',
                'reports',
                'booking_settings',
                'timed_report_emails', // daily reports + station report emails: switches, To and CC (owner 2026-11-12; ASSUMPTION admin + manager)
                'company_accounts', // company pays later (owner 2026-11-13): company list, statements, company payments
                'billing_on_account', // put a booking on a company account
                'waive_cancellation_fee', // lower or waive a cancellation fee (owner 2026-11-14: administrators + managers by default)
                'company_statement_emails', // the timed company statement email: switch, CC
                'visitor_analytics',
                'backup_management',
                'footer_management',
                'create_booking',
                'edit_booking',
                'cancel_booking',
                'checkin_guest',
                'checkout_guest',
                'checkin_room_not_ready', // override the clean-room check-in rule (logged)
                'correct_stay_after_checkout', // correct a checked-out room's dates (owner 2026-11-17: administrators + managers by default)
                'reactivate_booking', // put an expired booking back to pending at today's rate (owner 2026-11-29: administrators + managers by default)
                'room_dashboard',
                'individual_rooms',
                'block_rooms',
                'stock_dashboard',
                'stock_management',
                'stock_batches',
                'stock_orders',
                'pos_till',
                'pos_take_payment',
                'pos_float',
                'pos_discount',
                'pos_86',
                'pos_refund',
                'pos_force_serve',
                'restaurant_table_settle',
                'kds_view',
                'stock_count',
                'stock_count_approve', // approve / reject submitted stock counts (managers keep doing this without re-saving anyone's permissions)
                'stock_wastage',
                'stock_reports',
                'stock_budget',
                'stock_budget_manage',
                'bds_view',
                'cds_view',
                'offline_log_view',
                'room_service_view',
                'room_service_manage',
                'kds_reports',
                'printers_manage',   // Printers settings (owner 2026-11-09: managers and admin)
                'pos_all_tabs',
                'pos_void',
                'pos_stations_overview',
                'pos_shift_override',
                'ai_assistant_use',     // Assistant: chat (ASSUMPTION 2026-10-26, owner can change per person)
                'ai_assistant_actions', // Assistant: may confirm its action cards
                'ai_usage_view',        // Assistant: see usage and estimated cost
                'data_import',          // Import: bring stock lists in from Excel/CSV (owner 2026-11-03: admin + manager only; reaches existing managers through this default, no backfill rows needed)
                'stock_change_unit'     // Stock Items: Change main unit, e.g. bottle <-> shot (owner 2026-11-19: admin + manager by default)
            ]
        ],
        'receptionist' => [
            'label' => 'Receptionist',
            'description' => 'Handle front desk operations and check-ins',
            'icon' => 'fa-concierge-bell',
            'color' => '#28a745',
            'level' => 50,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'bookings',
                'calendar',
                'blocked_dates',
                'rooms',
                'room_maintenance',
                'housekeeping',
                'reviews',
                'gym',
                'create_booking',
                'checkin_guest',
                'checkout_guest',
                'room_dashboard',
                'individual_rooms',
                'block_rooms', // already blocked dates / set rooms out of service before this permission was enforced
                'room_service_view',
                'room_service_manage',
                'payment_add', // owner 2026-10-21: reception takes the payment and prints the receipt at checkout
                'receipts'
            ]
        ],
        'housekeeping' => [
            'label' => 'Housekeeping',
            'description' => 'Manage room cleaning and maintenance tasks',
            'icon' => 'fa-broom',
            'color' => '#6c757d',
            'level' => 25,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'housekeeping',
                'room_maintenance',
                'room_dashboard',
                'individual_rooms',
                'block_rooms' // could already set a room to Maintenance / Out of Order on Individual Rooms
            ]
        ],
        'accountant' => [
            'label' => 'Accountant',
            'description' => 'Manage financial records and invoices',
            'icon' => 'fa-calculator',
            'color' => '#fd7e14',
            'level' => 50,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'accounting',
                'pos_accounting',
                'payments',
                'receipts',
                'invoices',
                'payment_add',
                'refund_payment',
                'reports',
                'bookings',
                'company_accounts', // company pays later (owner 2026-11-13)
                'billing_on_account',
                // Dashboard money figures (owner 2026-11-11): finance team + administrators only. New keys reach existing
                // accountants through this default; nobody has a saved row for them yet, so no backfill rows are needed.
                'dashboard_takings',
                'dashboard_owed',
                'dashboard_pos_sales'
            ]
        ],
        'viewer' => [
            'label' => 'Viewer',
            'description' => 'Read-only access to view bookings and reports',
            'icon' => 'fa-eye',
            'color' => '#6c757d',
            'level' => 10,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'bookings',
                'calendar',
                'rooms',
                'reports'
            ]
        ],
        'restaurant_staff' => [
            'label' => 'Restaurant Staff',
            'description' => 'POS till operator — can only place orders, take payments and print/email receipts',
            'icon' => 'fa-cash-register',
            'color' => '#7E684B',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'pos_till',
                'pos_take_payment',
                'pos_float',
                'pos_discount',
                'stock_orders',
                'room_service_view',
                'room_service_manage'
            ]
        ],
        'chef' => [
            'label' => 'Chef / Kitchen',
            'description' => 'Kitchen Display System operator — view fired tickets and bump items as ready/served',
            'icon' => 'fa-utensils',
            'color' => '#c82333',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'kds_view',
                'stock_orders',
                'kds_reports'
            ]
        ],
        'bar_staff' => [
            'label' => 'Bar Staff',
            'description' => 'Bar Display System operator — view fired drink tickets, mark as ready/served',
            'icon' => 'fa-cocktail',
            'color' => '#5e35b1',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'bds_view',
                'stock_orders',
                'kds_reports'
            ]
        ],
        'coffee_staff' => [
            'label' => 'Coffee Bar Staff',
            'description' => 'Coffee Bar Display System operator — view fired coffee/tea tickets, mark as ready/served',
            'icon' => 'fa-mug-hot',
            'color' => '#6f4e37',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'cds_view',
                'stock_orders',
                'kds_reports'
            ]
        ],
        'room_service' => [
            'label' => 'Room Service',
            'description' => 'In-room dining operator — place room service orders, charge to folio, and confirm delivery',
            'icon' => 'fa-bell-concierge',
            'color' => '#0c8d6c',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'room_service_view',
                'room_service_manage',
                'pos_till',
                'pos_take_payment',
                'stock_orders'
            ]
        ],
        'gym_staff' => [
            'label' => 'Gym Staff',
            'description' => 'Front-desk gym operator — view and respond to membership inquiries, cannot edit package pricing',
            'icon' => 'fa-dumbbell',
            'color' => '#c62828',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'gym',
                'gym_checkin',
                'gym_reports'
            ]
        ],
        'conference_staff' => [
            'label' => 'Conference Staff',
            'description' => 'Handles conference bookings — confirm, cancel and complete enquiries, cannot edit rooms or invoicing',
            'icon' => 'fa-briefcase',
            'color' => '#5e35b1',
            'level' => 20,
            'is_system' => true,
            'permissions' => [
                'dashboard',
                'conference'
            ]
        ]
    ];
}

// ============================================
// PERMISSION DEFINITIONS
// ============================================

/**
 * Get all available permissions with metadata
 * Organized by category for UI display
 */
function getAllPermissions()
{
    return [
        // Core
        'dashboard' => [
            'label' => 'Dashboard',
            'description' => 'View the main dashboard',
            'icon' => 'fa-tachometer-alt',
            'category' => 'Core',
            'page' => 'dashboard.php',
            'group' => 'core'
        ],

        // Reservations
        'bookings' => [
            'label' => 'View Bookings',
            'description' => 'View booking list and details',
            'icon' => 'fa-calendar-check',
            'category' => 'Reservations',
            'page' => 'bookings.php',
            'group' => 'bookings_read'
        ],
        'create_booking' => [
            'label' => 'Create Bookings',
            'description' => 'Create new bookings manually',
            'icon' => 'fa-plus-circle',
            'category' => 'Reservations',
            'page' => 'create-booking.php',
            'group' => 'bookings_write'
        ],
        'edit_booking' => [
            'label' => 'Edit Bookings',
            'description' => 'Modify existing bookings',
            'icon' => 'fa-edit',
            'category' => 'Reservations',
            'page' => 'edit-booking.php',
            'group' => 'bookings_write'
        ],
        'quick_modify_booking' => [
            'label' => 'Quick Modify Bookings',
            'description' => 'Use quick modify actions from the bookings list',
            'icon' => 'fa-sliders-h',
            'category' => 'Reservations',
            'page' => 'bookings.php',
            'group' => 'bookings_write'
        ],
        'edit_booking_financials' => [
            'label' => 'Edit Booking Financials',
            'description' => 'Change booking amounts in quick modify and full edit screens',
            'icon' => 'fa-file-invoice-dollar',
            'category' => 'Reservations',
            'page' => 'edit-booking.php',
            'group' => 'bookings_write'
        ],
        'cancel_booking' => [
            'label' => 'Cancel Bookings',
            'description' => 'Cancel confirmed bookings',
            'icon' => 'fa-times-circle',
            'category' => 'Reservations',
            'page' => 'bookings.php',
            'group' => 'bookings_write'
        ],
        // Not in any role default: administrators have it, everyone else only when granted.
        'delete_booking' => [
            'label' => 'Delete & Restore Bookings',
            'description' => 'Delete a booking (moved to the Deleted filter with who, when and why) and restore deleted bookings',
            'icon' => 'fa-trash-can',
            'category' => 'Reservations',
            'page' => 'bookings.php',
            'group' => 'bookings_write'
        ],
        'calendar' => [
            'label' => 'Calendar View',
            'description' => 'View booking calendar',
            'icon' => 'fa-calendar',
            'category' => 'Reservations',
            'page' => 'calendar.php',
            'group' => 'bookings_read'
        ],
        'blocked_dates' => [
            'label' => 'Blocked Dates',
            'description' => 'Manage blocked/unavailable dates',
            'icon' => 'fa-ban',
            'category' => 'Reservations',
            'page' => 'blocked-dates.php',
            'group' => 'bookings_write'
        ],
        'block_rooms' => [
            'label' => 'Block Rooms',
            'description' => 'Take rooms off sale: block dates (room type or single room) and set a room to Maintenance or Out of Order',
            'icon' => 'fa-lock',
            'category' => 'Reservations',
            'page' => 'individual-rooms.php',
            'group' => 'bookings_write'
        ],

        // Guest Management
        'checkin_guest' => [
            'label' => 'Check-in Guests',
            'description' => 'Process guest check-ins',
            'icon' => 'fa-sign-in-alt',
            'category' => 'Guest Services',
            'page' => 'bookings.php',
            'group' => 'guest_services'
        ],
        'checkout_guest' => [
            'label' => 'Check-out Guests',
            'description' => 'Process guest check-outs',
            'icon' => 'fa-sign-out-alt',
            'category' => 'Guest Services',
            'page' => 'bookings.php',
            'group' => 'guest_services'
        ],
        'checkin_room_not_ready' => [
            'label' => 'Check-in to Room Not Clean',
            'description' => 'Check a guest in even though housekeeping has not marked the room clean (recorded in the booking timeline)',
            'icon' => 'fa-broom',
            'category' => 'Guest Services',
            'page' => 'bookings.php',
            'group' => 'guest_services'
        ],
        // Group bookings plan A8 (owner 2026-11-17): on for administrators and managers by default, grantable to any other
        // role or person on the permissions screen. Server-side check in booking-details.php and includes/stay-correction.php.
        'correct_stay_after_checkout' => [
            'label' => 'Correct Stay After Check-out',
            'description' => 'Correct the dates of a room that has already checked out (late arrival, early or late departure). The bill is re-worked at the booked rate; money going back is a refund or a credit note. A reason is always required and kept in the booking history',
            'icon' => 'fa-calendar-check',
            'category' => 'Guest Services',
            'page' => '', // not a page: Booking Details
            'group' => 'guest_services'
        ],
        // Reactivate an expired booking (owner 2026-11-29): on for administrators and managers by default. Server-side
        // check in booking-details.php and includes/booking-reactivate.php.
        'reactivate_booking' => [
            'label' => 'Reactivate Expired Booking',
            'description' => 'Put an expired booking back to pending when its room and dates are still free. It is re-priced at the rate of the day, shown before saving, and kept in the booking history',
            'icon' => 'fa-rotate-left',
            'category' => 'Guest Services',
            'page' => '', // not a page: Booking Details
            'group' => 'guest_services'
        ],
        'checkout_with_balance' => [
            'label' => 'Check-out With Balance',
            'description' => 'Check a guest out even though an outstanding balance remains on the booking (recorded in the booking timeline)',
            'icon' => 'fa-sign-out-alt',
            'category' => 'Guest Services',
            'page' => 'bookings.php',
            'group' => 'guest_services'
        ],

        // Property Management
        'rooms' => [
            'label' => 'Room Management',
            'description' => 'Manage room types, prices, and facilities',
            'icon' => 'fa-bed',
            'category' => 'Property',
            'page' => 'room-management.php',
            'group' => 'rooms_read'
        ],
        'individual_rooms' => [
            'label' => 'Individual Rooms',
            'description' => 'Manage individual room assignments',
            'icon' => 'fa-door-open',
            'category' => 'Property',
            'page' => 'individual-rooms.php',
            'group' => 'rooms_read'
        ],
        'room_dashboard' => [
            'label' => 'Room Dashboard',
            'description' => 'View room status and housekeeping dashboard',
            'icon' => 'fa-th-large',
            'category' => 'Property',
            'page' => 'room-dashboard.php',
            'group' => 'rooms_read'
        ],
        'room_maintenance' => [
            'label' => 'Room Maintenance',
            'description' => 'Manage room maintenance schedules',
            'icon' => 'fa-tools',
            'category' => 'Property',
            'page' => 'room-maintenance.php',
            'group' => 'rooms_write'
        ],
        'housekeeping' => [
            'label' => 'Housekeeping',
            'description' => 'Manage housekeeping assignments',
            'icon' => 'fa-broom',
            'category' => 'Property',
            'page' => 'housekeeping.php',
            'group' => 'housekeeping'
        ],
        'gallery' => [
            'label' => 'Gallery',
            'description' => 'Manage hotel gallery images',
            'icon' => 'fa-images',
            'category' => 'Property',
            'page' => 'gallery-management.php',
            'group' => 'media'
        ],
        'media_management' => [
            'label' => 'Media Portal',
            'description' => 'Access the centralized media portal',
            'icon' => 'fa-photo-video',
            'category' => 'Property',
            'page' => 'media-management.php',
            'group' => 'media'
        ],
        'media_create' => [
            'label' => 'Create Media',
            'description' => 'Upload and create media items',
            'icon' => 'fa-upload',
            'category' => 'Property',
            'page' => 'media-management.php',
            'group' => 'media_write'
        ],
        'media_edit' => [
            'label' => 'Edit Media',
            'description' => 'Edit media items',
            'icon' => 'fa-edit',
            'category' => 'Property',
            'page' => 'media-management.php',
            'group' => 'media_write'
        ],
        'media_delete' => [
            'label' => 'Delete Media',
            'description' => 'Delete media items',
            'icon' => 'fa-trash-alt',
            'category' => 'Property',
            'page' => 'media-management.php',
            'group' => 'media_write'
        ],
        'conference' => [
            'label' => 'Conference Bookings',
            'description' => 'View conference room page and handle day-to-day booking status (confirm, cancel, complete, notes)',
            'icon' => 'fa-briefcase',
            'category' => 'Property',
            'page' => 'conference-management.php',
            'group' => 'conference'
        ],
        'conference_rooms' => [
            'label' => 'Manage Conference Rooms',
            'description' => 'Add, edit, delete and toggle conference room facilities',
            'icon' => 'fa-door-open',
            'category' => 'Property',
            'page' => 'conference-management.php',
            'group' => 'conference'
        ],
        'conference_financials' => [
            'label' => 'Conference Invoicing & Pricing',
            'description' => 'Send conference invoices/quotations and edit booking amounts',
            'icon' => 'fa-file-invoice-dollar',
            'category' => 'Property',
            'page' => 'conference-management.php',
            'group' => 'conference'
        ],
        'gym' => [
            'label' => 'Gym Inquiries',
            'description' => 'View gym membership inquiries',
            'icon' => 'fa-dumbbell',
            'category' => 'Property',
            'page' => 'gym-inquiries.php',
            'group' => 'gym'
        ],
        'gym_packages' => [
            'label' => 'Manage Gym Packages',
            'description' => 'Add, edit and price gym membership packages',
            'icon' => 'fa-tags',
            'category' => 'Property',
            'page' => 'gym-management.php',
            'group' => 'gym'
        ],
        'gym_financials' => [
            'label' => 'Gym Invoicing & Pricing',
            'description' => 'Send gym membership invoices/quotations and edit booking amounts',
            'icon' => 'fa-file-invoice-dollar',
            'category' => 'Property',
            'page' => 'gym-inquiries.php',
            'group' => 'gym'
        ],
        'gym_checkin' => [
            'label' => 'Gym Check-In Scanner',
            'description' => 'Scan member barcodes to check members in and out of the gym',
            'icon' => 'fa-barcode',
            'category' => 'Property',
            'page' => 'gym-checkin.php',
            'group' => 'gym'
        ],
        'gym_reports' => [
            'label' => 'Gym Reports',
            'description' => 'Membership, attendance and outstanding-balance analytics for the gym',
            'icon' => 'fa-chart-line',
            'category' => 'Property',
            'page' => 'gym-reports.php',
            'group' => 'gym'
        ],
        'gym_logs' => [
            'label' => 'Gym Member History',
            'description' => 'View the full change/audit log for gym membership records (identity, pricing, status)',
            'icon' => 'fa-clock-rotate-left',
            'category' => 'Property',
            'page' => 'gym-members.php',
            'group' => 'gym'
        ],

        // Content Management
        'menu' => [
            'label' => 'Menu',
            'description' => 'Manage restaurant menu',
            'icon' => 'fa-utensils',
            'category' => 'Content',
            'page' => 'menu-management.php',
            'group' => 'content'
        ],

        // Restaurant & Stock Management
        'stock_dashboard' => [
            'label' => 'Stock Dashboard',
            'description' => 'View stock levels, low-stock and expiry alerts',
            'icon' => 'fa-boxes',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-dashboard.php',
            'group' => 'stock_read'
        ],
        'stock_management' => [
            'label' => 'Ingredients & Recipes',
            'description' => 'Manage ingredients and recipes for menu items',
            'icon' => 'fa-carrot',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-ingredients.php',
            'group' => 'stock_write'
        ],
        'printers_manage' => [
            'label' => 'Printers',
            'description' => 'Set up receipt and kitchen printers, test print and reprint tickets',
            'icon' => 'fa-print',
            'category' => 'Restaurant & Stock',
            'page' => 'printers.php',
            'group' => 'stock_write'
        ],
        'stock_batches' => [
            'label' => 'Batch Tracker',
            'description' => 'Manage stock batches, expiry and supplier info',
            'icon' => 'fa-layer-group',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-batches.php',
            'group' => 'stock_write'
        ],
        'stock_orders' => [
            'label' => 'Restaurant Orders (POS)',
            'description' => 'Place restaurant orders and deduct stock',
            'icon' => 'fa-receipt',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-orders.php',
            'group' => 'stock_write'
        ],
        'pos_till' => [
            'label' => 'POS Till (Touch)',
            'description' => 'Modern touchscreen till for restaurant staff',
            'icon' => 'fa-cash-register',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_take_payment' => [
            'label' => 'POS Take Payment & Settle',
            'description' => 'Take payment on the till: Pay now, settle tabs and split bills. Without it the till only fires orders and runs tabs (e.g. FOH / waiters); the bill is settled from Orders & Tabs by someone who has it',
            'icon' => 'fa-credit-card',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_float' => [
            'label' => 'POS Opening Float',
            'description' => 'Declare an opening cash float at the start of a shift',
            'icon' => 'fa-coins',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_discount' => [
            'label' => 'POS Discounts',
            'description' => 'Apply a discount (% preset or custom amount) to POS orders and tab settlements',
            'icon' => 'fa-tag',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_86' => [
            'label' => 'POS Quick-86 Items',
            'description' => 'Toggle menu item availability (86\'d) directly from the POS till',
            'icon' => 'fa-ban',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_refund' => [
            'label' => 'POS Refunds',
            'description' => 'Process refunds on paid POS orders from the Recent panel',
            'icon' => 'fa-rotate-left',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_force_serve' => [
            'label' => 'POS Force-Serve Tab',
            'description' => 'Settle a tab whose kitchen items were never bumped (e.g. stranded from an earlier shift), forcing them to served so the tab can be paid',
            'icon' => 'fa-triangle-exclamation',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_all_tabs' => [
            'label' => 'POS All Cashiers\' Tabs',
            'description' => 'See, add to and settle every cashier\'s open tabs. Without it, staff only see and work on the tabs they opened',
            'icon' => 'fa-users',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_void' => [
            'label' => 'POS Void Tabs',
            'description' => 'Void open tabs from the till, one at a time or in bulk (audit-logged). Cancelling an order before the kitchen starts it does not need this permission.',
            'icon' => 'fa-ban',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_delete_order' => [
            'label' => 'Delete Orders',
            'description' => 'Permanently delete ANY restaurant/POS order at any time (open, paid, voided, cancelled, even in a closed shift). Stock is put back, payments and folio charges are removed, past Z-reports / End of Day change, and a permanent deletion record is kept. Administrators only by default - grant to named people only.',
            'icon' => 'fa-trash-can',
            'category' => 'Stations',
            'page' => 'stock-orders.php',
            'group' => 'stations'
        ],
        'pos_stations_overview' => [
            'label' => 'POS Station Overview',
            'description' => 'From the till: live Kitchen, Bar and Coffee boards, today\'s order list and order timelines',
            'icon' => 'fa-layer-group',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'pos_shift_override' => [
            'label' => 'POS Shift Override',
            'description' => 'Close a cashier shift that does not balance, with a recorded reason',
            'icon' => 'fa-user-shield',
            'category' => 'Stations',
            'page' => 'pos.php',
            'group' => 'stations'
        ],
        'restaurant_table_settle' => [
            'label' => 'Settle Restaurant Tables',
            'description' => 'Take payment and close active dine-in tables directly from the restaurant tables page',
            'icon' => 'fa-hand-holding-dollar',
            'category' => 'Stations',
            'page' => 'restaurant-tables.php',
            'group' => 'stations'
        ],
        'kds_view' => [
            'label' => 'Kitchen Display (KDS)',
            'description' => 'Touchscreen kitchen display for chefs to bump items as ready/served',
            'icon' => 'fa-utensils',
            'category' => 'Stations',
            'page' => 'kds.php',
            'group' => 'stations'
        ],
        'bds_view' => [
            'label' => 'Bar Display (BDS)',
            'description' => 'Touchscreen bar display for bartenders to bump drink tickets as ready/served',
            'icon' => 'fa-cocktail',
            'category' => 'Stations',
            'page' => 'bds.php',
            'group' => 'stations'
        ],
        'cds_view' => [
            'label' => 'Coffee Bar Display (CDS)',
            'description' => 'Touchscreen display for the coffee bar — espresso, tea, hot drinks',
            'icon' => 'fa-mug-hot',
            'category' => 'Stations',
            'page' => 'cds.php',
            'group' => 'stations'
        ],
        'kds_reports' => [
            'label' => 'Station Reports (KDS/BDS/CDS)',
            'description' => 'View daily KDS/BDS/CDS production reports, export CSV, email end-of-day summary',
            'icon' => 'fa-file-chart-line',
            'category' => 'Stations',
            'page' => 'kds-report.php',
            'group' => 'stations'
        ],
        'room_service_view' => [
            'label' => 'Room Service Dashboard',
            'description' => 'View live in-room dining orders, delivery queue and folio sync status',
            'icon' => 'fa-bell-concierge',
            'category' => 'Stations',
            'page' => 'room-service-dashboard.php',
            'group' => 'stations'
        ],
        'room_service_manage' => [
            'label' => 'Manage Room Service',
            'description' => 'Place in-room dining orders, mark delivered, post charges to booking folios',
            'icon' => 'fa-utensils',
            'category' => 'Stations',
            'page' => 'room-service-dashboard.php',
            'group' => 'stations'
        ],
        'stock_count' => [
            'label' => 'Stock Count & Variance',
            'description' => 'Physical stock counts and theft / variance reconciliation',
            'icon' => 'fa-clipboard-check',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-count.php',
            'group' => 'stock_write'
        ],
        'stock_count_approve' => [
            'label' => 'Approve stock counts',
            'description' => 'Approve or reject a submitted stock count (the person who counted can never approve their own opening count). Also tick Stock Count & Variance so they can open the page. Approvers get an email when a count is waiting',
            'icon' => 'fa-clipboard-check',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-count.php',
            'group' => 'stock_write'
        ],
        // Import (stock lists from Excel/CSV). Needs this AND Ingredients & Recipes; ships OFF behind the data_import_enabled setting.
        'data_import' => [
            'label' => 'Import',
            'description' => 'Use Import to bring stock lists in from Excel/CSV files',
            'icon' => 'fa-file-import',
            'category' => 'Restaurant & Stock',
            'page' => 'data-import.php',
            'group' => 'stock_write'
        ],
        // Change main unit (Step U3, owner 2026-11-19): switch an item between its two measures (bottle <-> shot); everything
        // using the item is rescaled at once. Needs this AND Ingredients & Recipes (stock_management).
        'stock_change_unit' => [
            'label' => 'Change main unit',
            'description' => 'Switch a stock item between its two measures (for example bottle and shot); stock, batches, recipes and open orders are converted',
            'icon' => 'fa-arrow-right-arrow-left',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-ingredients.php',
            'group' => 'stock_write'
        ],
        'stock_wastage' => [
            'label' => 'Wastage Log',
            'description' => 'Record and review ingredient wastage',
            'icon' => 'fa-trash-alt',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-wastage.php',
            'group' => 'stock_write'
        ],
        'stock_reports' => [
            'label' => 'Stock Reports',
            'description' => 'Inventory, usage, wastage, yield and expiry reports',
            'icon' => 'fa-chart-area',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-reports.php',
            'group' => 'stock_read'
        ],
        'stock_budget' => [
            'label' => 'Stock Budget (view)',
            'description' => 'See the monthly stock budget: spent, already ordered and left to spend per category',
            'icon' => 'fa-scale-balanced',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-budget.php',
            'group' => 'stock_read'
        ],
        'stock_budget_manage' => [
            'label' => 'Stock Budget (set & approve)',
            'description' => 'Set monthly stock budgets and approve purchase orders that go over a budget that needs approval',
            'icon' => 'fa-scale-balanced',
            'category' => 'Restaurant & Stock',
            'page' => 'stock-budget.php',
            'group' => 'stock_write'
        ],
        'events' => [
            'label' => 'Events',
            'description' => 'Manage hotel events',
            'icon' => 'fa-calendar-alt',
            'category' => 'Content',
            'page' => 'events-management.php',
            'group' => 'content'
        ],
        'events_bookings' => [
            'label' => 'Event Bookings',
            'description' => 'View event RSVPs/bookings and handle day-to-day status (confirm, cancel, complete, notes)',
            'icon' => 'fa-calendar-check',
            'category' => 'Content',
            'page' => 'events-inquiries.php',
            'group' => 'content'
        ],
        'events_financials' => [
            'label' => 'Event Invoicing & Pricing',
            'description' => 'Send event booking invoices/quotations and edit booking amounts',
            'icon' => 'fa-file-invoice-dollar',
            'category' => 'Content',
            'page' => 'events-inquiries.php',
            'group' => 'content'
        ],
        'reviews' => [
            'label' => 'Reviews',
            'description' => 'Manage guest reviews',
            'icon' => 'fa-star',
            'category' => 'Content',
            'page' => 'reviews.php',
            'group' => 'content'
        ],
        'contact' => [
            'label' => 'Contact Inquiries',
            'description' => 'View and manage contact form submissions',
            'icon' => 'fa-envelope',
            'category' => 'Content',
            'page' => 'contact-inquiries.php',
            'group' => 'content'
        ],

        // Finance
        'accounting' => [
            'label' => 'Accounting',
            'description' => 'View accounting dashboard',
            'icon' => 'fa-calculator',
            'category' => 'Finance',
            'page' => 'accounting-dashboard.php',
            'group' => 'accounting_read'
        ],
        'pos_accounting' => [
            'label' => 'POS Accounting',
            'description' => 'Review POS sales and close cashier shifts from accounting',
            'icon' => 'fa-cash-register',
            'category' => 'Finance',
            'page' => 'pos-accounting.php',
            'group' => 'accounting_write'
        ],
        'payments' => [
            'label' => 'View Payments',
            'description' => 'View payment records',
            'icon' => 'fa-money-bill-wave',
            'category' => 'Finance',
            'page' => 'payments.php',
            'group' => 'payments_read'
        ],
        'receipts' => [
            'label' => 'Receipts',
            'description' => 'Generate, send, export and audit payment receipts',
            'icon' => 'fa-receipt',
            'category' => 'Finance',
            'page' => 'receipts.php',
            'group' => 'payments_read'
        ],
        'payment_add' => [
            'label' => 'Add Payments',
            'description' => 'Add new payment records',
            'icon' => 'fa-plus-circle',
            'category' => 'Finance',
            'page' => 'payment-add.php',
            'group' => 'payments_write'
        ],
        'refund_payment' => [
            'label' => 'Issue & settle refunds',
            'description' => 'Issue refunds and move them through pending, processing, completed or failed',
            'icon' => 'fa-undo',
            'category' => 'Finance',
            'page' => 'payment-refund.php',
            'group' => 'payments_write'
        ],
        // Owner 2026-11-12: "Adjusting payment by admin or super admin or anyone with permission." On for administrators
        // and super admins (they hold every key); in no other role's defaults, so anyone else needs it granted in
        // Staff & Access > Permissions. Not a page: the Edit payment dialog on Payment details
        // (admin/includes/payment-edit.php enforces it server-side).
        'payment_edit' => [
            'label' => 'Edit payments',
            'description' => 'Correct a payment already taken on a room booking (amount, method, date, reference, notes) with a required reason. The booking balance, receipt and History follow the change. On for administrators; grant it to anyone else who may correct payments',
            'icon' => 'fa-pen-to-square',
            'category' => 'Finance',
            'page' => '', // not a page: the Edit payment dialog on Payment details
            'group' => 'payments_write'
        ],
        // Dashboard figures (owner 2026-11-11): the business's money standing on the Dashboard. Not pages; by default
        // administrators and accountants only. Each card follows its own key so the owner can grant one at a time.
        'dashboard_takings' => [
            'label' => 'See takings on the Dashboard',
            'description' => 'Shows the business\'s money standing: the Takings today card, the 7-day takings chart and the rooms & services takings line on the Dashboard',
            'icon' => 'fa-coins',
            'category' => 'Dashboard figures',
            'page' => '', // not a page: cards on the Dashboard
            'group' => 'reports'
        ],
        'dashboard_owed' => [
            'label' => 'See Owed to us on the Dashboard',
            'description' => 'Shows the business\'s money standing: the Owed to us card (everything guests and clients still owe) and its details on the Dashboard, and the Owed to us card, Receivables tab and balances owed on the Accounting Dashboard',
            'icon' => 'fa-file-invoice-dollar',
            'category' => 'Dashboard figures',
            'page' => '', // not a page: cards on the Dashboard and the Accounting Dashboard
            'group' => 'reports'
        ],
        'dashboard_pos_sales' => [
            'label' => 'See restaurant / till sales on the Dashboard',
            'description' => 'Shows the business\'s money standing: the restaurant / till sales card and the till sales line on the Dashboard',
            'icon' => 'fa-cash-register',
            'category' => 'Dashboard figures',
            'page' => '', // not a page: cards on the Dashboard
            'group' => 'reports'
        ],
        'edit_templates' => [
            'label' => 'Edit message templates',
            // Administrators only (owner 2026-11-11): templates carry bank details and payment wording, same tier as bank details.
            'description' => 'Administrators only. Open Settings > Email Templates and change the wording guests receive: booking email and PDF templates, and the receipt email and WhatsApp templates. Gives no other settings access (receipt templates on the Receipts page also need Receipts access); without it the templates are preview-only.',
            'icon' => 'fa-file-pen',
            'category' => 'Settings',
            'page' => 'email-templates.php',
            'group' => 'settings'
        ],
        'finance_settings' => [
            'label' => 'Change VAT & refund settings',
            // Administrators only (owner 2026-11-11): VAT, refund rules, bank details and document footer/terms.
            'description' => 'Administrators only. Change the VAT mode, VAT rate, the refund and cancellation rules, the bank and payment details and the document footer and terms',
            'icon' => 'fa-percent',
            'category' => 'Finance',
            'page' => 'accounting-dashboard.php',
            'group' => 'payments_write'
        ],
        'company_accounts' => [
            'label' => 'Company accounts',
            'description' => 'Companies that pay later (on account / LPO): their bookings, statements and the payments they send',
            'icon' => 'fa-building',
            'category' => 'Finance',
            'page' => 'billing-accounts.php',
            'group' => 'invoices'
        ],
        'billing_on_account' => [
            'label' => 'Put bookings on a company account',
            'description' => 'Choose the company that pays a booking later (LPO, due date, who pays extras). The company share is not chased from the guest and does not block checkout',
            'icon' => 'fa-handshake',
            'category' => 'Finance',
            'page' => '', // not a page: the Who pays panel on Booking Details
            'group' => 'invoices'
        ],
        // Owner 2026-11-14 (cancellation policies): on for administrators and managers by default, grantable to any other
        // role or person on the permissions screen. Server-side check in cancelRoomBookingSettled and booking-details.
        'waive_cancellation_fee' => [
            'label' => 'Lower or waive cancellation fees',
            'description' => 'Lower or waive the cancellation fee a booking owes under its cancellation policy, when cancelling or afterwards (a reason is always required and kept in the booking history)',
            'icon' => 'fa-hand-holding-dollar',
            'category' => 'Finance',
            'page' => '', // not a page: the cancel forms and Booking Details
            'group' => 'payments_write'
        ],
        'invoices' => [
            'label' => 'Invoices',
            'description' => 'View and manage invoices',
            'icon' => 'fa-file-invoice-dollar',
            'category' => 'Finance',
            'page' => 'invoices.php',
            'group' => 'invoices'
        ],
        'reports' => [
            'label' => 'Reports',
            'description' => 'View financial and booking reports',
            'icon' => 'fa-chart-bar',
            'category' => 'Finance',
            'page' => 'reports.php',
            'group' => 'reports'
        ],
        'offline_log_view' => [
            'label' => 'Offline Activity Log',
            'description' => 'View offline-queued POS/KDS actions and when they synced back online',
            'icon' => 'fa-cloud-arrow-up',
            'category' => 'Stations',
            'page' => 'offline-log.php',
            'group' => 'stations'
        ],
        'system_logs' => [
            'label' => 'System Logs',
            'description' => 'View live operational, API, backup, cache, WhatsApp and error logs',
            'icon' => 'fa-clipboard-list',
            'category' => 'System',
            'page' => 'system-logs.php',
            'group' => 'system'
        ],
        'visitor_analytics' => [
            'label' => 'Visitor Analytics',
            'description' => 'View website visitor statistics',
            'icon' => 'fa-chart-line',
            'category' => 'Finance',
            'page' => 'visitor-analytics.php',
            'group' => 'analytics'
        ],

        // Settings
        'section_headers' => [
            'label' => 'Section Headers',
            'description' => 'Manage page section headers',
            'icon' => 'fa-heading',
            'category' => 'Settings',
            'page' => 'section-headers-management.php',
            'group' => 'settings_advanced'
        ],
        'footer_management' => [
            'label' => 'Footer Management',
            'description' => 'Manage footer links, policies, contact and social info',
            'icon' => 'fa-layer-group',
            'category' => 'Content',
            'page' => 'footer-management.php',
            'group' => 'content'
        ],
        'booking_settings' => [
            'label' => 'Hotel Settings',
            'description' => 'Hotel details, policies, booking rules, email server and notifications (Settings > Hotel Settings)',
            'icon' => 'fa-cog',
            'category' => 'Settings',
            'page' => 'booking-settings.php',
            'group' => 'settings'
        ],
        'company_statement_emails' => [
            'label' => 'Company statement emails',
            'description' => 'Switch the timed company statement email on or off and choose who is copied (Settings > Automated Emails). The statement goes to each company billing email',
            'icon' => 'fa-building',
            'category' => 'Settings',
            'page' => '', // not a page: the company statement switch and CC inside Automated Emails
            'group' => 'settings'
        ],
        'timed_report_emails' => [
            'label' => 'Timed report emails',
            'description' => 'Switch the daily reports and station report emails on or off and choose who gets them and who is copied (Settings > Automated Emails)',
            'icon' => 'fa-clock',
            'category' => 'Settings',
            'page' => '', // not a page: the report-email switches and recipients inside Automated Emails
            'group' => 'settings'
        ],
        'module_settings' => [
            'label' => 'Module Settings',
            'description' => 'Enable/disable modules and apply business presets for the whole installation',
            'icon' => 'fa-puzzle-piece',
            'category' => 'Settings',
            'page' => 'module-settings.php',
            'group' => 'settings_advanced'
        ],
        'pages' => [
            'label' => 'Page Management',
            'description' => 'Enable, disable and reorder website pages',
            'icon' => 'fa-file-alt',
            'category' => 'Settings',
            'page' => 'page-management.php',
            'group' => 'settings_advanced'
        ],
        'cache' => [
            'label' => 'Cache Management',
            'description' => 'Manage website cache',
            'icon' => 'fa-bolt',
            'category' => 'Settings',
            'page' => 'cache-management.php',
            'group' => 'settings_advanced'
        ],
        // Clear Stock Data (owner 2026-11-06): administrator role only. It is NOT in the manager default list; the page also hard-checks role === 'admin'.
        'data_reset' => [
            'label' => 'Clear Stock Data',
            'description' => 'Remove stock data (items, batches, recipes, suppliers, purchase orders, budgets) after a backup, with an undo; wipe stock counts and the stock they added (no undo, full backup only); delete Import history entries. Administrator accounts only',
            'icon' => 'fa-eraser',
            'category' => 'Settings',
            'page' => 'stock-clear.php',
            'group' => 'settings_advanced'
        ],
        // Wipe all stock (owner 2026-11-16): Tier S, in no role default. Opens Clear Stock Data for its own top section only.
        'stock_wipe_all' => [
            'label' => 'Wipe all stock (full reset)',
            'description' => 'Remove every stock item, batch, count, adjustment, wastage record, receiving entry, barcode, recipe line and recipe, supplier, purchase order and budget, plus all Import history, in one step after a full backup. Stock value goes to 0. Sales, orders, payments, bookings and menu items are not touched. Administrator accounts only',
            'icon' => 'fa-eraser',
            'category' => 'Settings',
            'page' => 'stock-clear.php',
            'group' => 'settings_advanced'
        ],
        // Licence status (2026-11-07): administrator role only. Not in any role default; the page also hard-checks role === 'admin'.
        'licence' => [
            'label' => 'Licence',
            'description' => 'See the licence status, payment dates and check the licence now. Administrator accounts only',
            'icon' => 'fa-id-card',
            'category' => 'Settings',
            'page' => 'licence.php',
            'group' => 'settings_advanced'
        ],
        'backup_management' => [
            'label' => 'Backup Management',
            'description' => 'Run and view database backups (downloading needs an administrator; restoring needs "Restore the database from a backup")',
            'icon' => 'fa-database',
            'category' => 'Settings',
            'page' => 'backup-management.php',
            'group' => 'settings_advanced'
        ],
        'api_keys' => [
            'label' => 'API Keys',
            'description' => 'Manage API access keys',
            'icon' => 'fa-key',
            'category' => 'Settings',
            'page' => 'api-keys.php',
            'group' => 'settings_advanced'
        ],
        'whatsapp_settings' => [
            'label' => 'WhatsApp Settings',
            'description' => 'Configure WhatsApp integration',
            'icon' => 'fa-whatsapp',
            'category' => 'Settings',
            'page' => 'whatsapp-settings.php',
            'group' => 'settings'
        ],
        'facebook_settings' => [
            'label' => 'Facebook Settings',
            'description' => 'Configure Facebook Page posting',
            'icon' => 'fa-facebook-f',
            'category' => 'Settings',
            'page' => 'facebook-settings.php',
            'group' => 'settings'
        ],

        // Permission tiers (owner 2026-11-11). Not pages: switches inside Hotel Settings and Backups.
        'email_server_settings' => [
            'label' => 'Change the email server (SMTP)',
            'description' => 'Super admin only. Change the email server, its sign-in and password, the security type, development mode, the staff copy (BCC) switch, the email log and email preview',
            'icon' => 'fa-server',
            'category' => 'Settings',
            'page' => '', // not a page: the email server part of Hotel Settings
            'group' => 'settings_advanced'
        ],
        'backup_restore' => [
            'label' => 'Restore the database from a backup',
            'description' => 'Super admin only. Replace all current data with a backup copy (a safety backup is taken first)',
            'icon' => 'fa-undo',
            'category' => 'Settings',
            'page' => '', // not a page: the Restore button on Backups
            'group' => 'settings_advanced'
        ],
        'site_switches' => [
            'label' => 'Take the website or bookings offline, change booking numbering and service channels',
            'description' => 'Administrators only. Switch online booking or the whole website on and off, change what guests see while booking is off, the maintenance message, the booking reference prefix, and the conference, gym and restaurant channels and their notification emails',
            'icon' => 'fa-power-off',
            'category' => 'Settings',
            'page' => '', // not a page: switches inside Hotel Settings
            'group' => 'settings_advanced'
        ],

        // Assistant (staff chat helper). Off until switched on in Assistant Settings.
        'ai_assistant_use' => [
            'label' => 'Use the Assistant',
            'description' => 'Ask the Assistant questions in the chat panel (it only sees what this person can see)',
            'icon' => 'fa-comments',
            'category' => 'Assistant',
            'page' => 'ai-chat.php',
            'group' => 'assistant'
        ],
        'ai_assistant_actions' => [
            'label' => 'Confirm Assistant actions',
            'description' => 'Confirm the actions the Assistant suggests (each one runs the normal screen action and its checks)',
            'icon' => 'fa-check-double',
            'category' => 'Assistant',
            'page' => 'ai-action.php',
            'group' => 'assistant'
        ],
        'ai_settings' => [
            'label' => 'Assistant Settings',
            'description' => 'Switch the Assistant on or off, add provider keys, choose models, set budgets',
            'icon' => 'fa-comments',
            'category' => 'Settings',
            'page' => 'ai-settings.php',
            'group' => 'assistant'
        ],
        'ai_usage_view' => [
            'label' => 'Assistant Usage',
            'description' => 'See Assistant usage and estimated cost per person, day and model',
            'icon' => 'fa-chart-bar',
            'category' => 'Assistant',
            'page' => 'ai-usage.php',
            'group' => 'assistant'
        ],

        // User Management
        'user_management' => [
            'label' => 'User Management',
            'description' => 'Access user management page',
            'icon' => 'fa-users-cog',
            'category' => 'Administration',
            'page' => 'user-management.php',
            'group' => 'users_management'
        ],
        'user_create' => [
            'label' => 'Create Users',
            'description' => 'Create new admin users',
            'icon' => 'fa-user-plus',
            'category' => 'Administration',
            'page' => 'user-management.php',
            'group' => 'users_management'
        ],
        'user_edit' => [
            'label' => 'Edit Users',
            'description' => 'Edit existing admin users',
            'icon' => 'fa-user-edit',
            'category' => 'Administration',
            'page' => 'user-management.php',
            'group' => 'users_management'
        ],
        'user_delete' => [
            'label' => 'Delete Users',
            'description' => 'Delete admin users',
            'icon' => 'fa-user-minus',
            'category' => 'Administration',
            'page' => 'user-management.php',
            'group' => 'users_management'
        ],
        'user_permissions' => [
            'label' => 'Assign Permissions',
            'description' => 'Grant/revoke permissions for users',
            'icon' => 'fa-shield-alt',
            'category' => 'Administration',
            'page' => 'user-management.php',
            'group' => 'users_management'
        ],

        // Restriction (owner 2026-11-10): ticking it TAKES AWAY every change. No role has it by default; see
        // includes/view-only.php. Everyone is also view only while a free trial is set to view only on the licence panel.
        'view_only' => [
            'label' => 'View only (cannot change anything)',
            'description' => 'Can open and read everything they are allowed to see, but cannot add, change or delete anything. Buttons that would change something are greyed out.',
            'icon' => 'fa-eye',
            'category' => 'Core',
            'page' => '', // not a page: a restriction
            'group' => 'core'
        ]
    ];
}

/**
 * Get permission groups for organizing permissions in UI
 */
function getPermissionGroups()
{
    return [
        'core' => ['label' => 'Core Access', 'description' => 'Basic system access'],
        'bookings_read' => ['label' => 'View Bookings', 'description' => 'Read-only booking access'],
        'bookings_write' => ['label' => 'Manage Bookings', 'description' => 'Create, edit, cancel bookings'],
        'guest_services' => ['label' => 'Guest Services', 'description' => 'Check-in and check-out'],
        'rooms_read' => ['label' => 'View Rooms', 'description' => 'View room information'],
        'rooms_write' => ['label' => 'Manage Rooms', 'description' => 'Edit room settings'],
        'housekeeping' => ['label' => 'Housekeeping', 'description' => 'Cleaning and maintenance'],
        'media' => ['label' => 'View Media', 'description' => 'Access media library'],
        'media_write' => ['label' => 'Manage Media', 'description' => 'Upload, edit, delete media'],
        'content' => ['label' => 'Content Management', 'description' => 'Menu, events, reviews'],
        'accounting_read' => ['label' => 'View Accounting', 'description' => 'Read-only financial access'],
        'payments_read' => ['label' => 'View Payments', 'description' => 'View payment records'],
        'payments_write' => ['label' => 'Manage Payments', 'description' => 'Add and edit payments'],
        'invoices' => ['label' => 'Invoices', 'description' => 'Invoice management'],
        'reports' => ['label' => 'Reports', 'description' => 'Financial and analytics reports'],
        'analytics' => ['label' => 'Analytics', 'description' => 'Visitor statistics'],
        'system' => ['label' => 'System Logs', 'description' => 'Operational and sync logs'],
        'stations' => ['label' => 'Stations', 'description' => 'POS, KDS, BDS, CDS, Room Service station access'],
        'settings' => ['label' => 'Basic Settings', 'description' => 'Common configuration'],
        'settings_advanced' => ['label' => 'Advanced Settings', 'description' => 'System configuration'],
        'users_management' => ['label' => 'User Management', 'description' => 'Create, edit, delete users and manage permissions'],
        'conference' => ['label' => 'Conference', 'description' => 'Conference room management'],
        'gym' => ['label' => 'Gym', 'description' => 'Gym inquiries'],
        'assistant' => ['label' => 'Assistant', 'description' => 'Staff chat helper: use it, confirm its actions, set it up, see usage']
    ];
}

// ============================================
// PERMISSION CHECKING FUNCTIONS
// ============================================

/**
 * Get the default permissions for a specific role
 */
function getDefaultPermissionsForRole(string $role)
{
    $roles = getAllRoles();

    if (!isset($roles[$role])) {
        return ['dashboard']; // Minimal access for unknown roles
    }

    $roleData = $roles[$role];

    // null means all permissions (admin)
    if ($roleData['permissions'] === null) {
        return array_keys(getAllPermissions());
    }

    return $roleData['permissions'];
}

// ============================================
// PERMISSION TIERS (owner 2026-11-11)
// ============================================
// "Admin can only do so much while super is everything." Two lists, one pure rule (rh_permission_resolve) used by both
// hasPermission() and getUserPermissions() so they can never disagree. view_only is a restriction and is in neither list.

/**
 * Tier S - system plumbing and security: super admins only. A plain administrator has these only when a super admin
 * switched them on for that administrator. While no active super admin exists, plain administrators keep them (nobody is
 * locked out). Never available to any other role.
 */
function rh_super_only_permissions(): array
{
    return ['api_keys', 'ai_settings', 'module_settings', 'data_reset', 'whatsapp_settings', 'facebook_settings',
            'email_server_settings', 'backup_restore', 'stock_wipe_all'];
}

/**
 * Tier A - administrators only (super or plain). Every other role is refused these even when an older saved permission
 * row says granted: such a row can no longer give a manager bank details, templates or staff accounts. Includes Tier S.
 */
function rh_admin_only_permissions(): array
{
    return array_merge(['user_management', 'user_create', 'user_edit', 'user_delete', 'user_permissions',
            'finance_settings', 'edit_templates', 'system_logs', 'cache', 'pages', 'section_headers', 'licence',
            'site_switches'], rh_super_only_permissions());
}

/**
 * The one permission rule (pure, no database), owner 2026-11-11.
 * $explicitRow: the person's own saved row for this key (null = none). For an administrator's view_only pass whether
 *   "View only" is ticked for them. $superDenies / $superGrants: key => true, rows a super-admin account wrote for this
 *   administrator (is_granted 0 / 1). $activeSuperCount: active super admins (0 = fallback: plain administrators keep Tier S).
 */
function rh_permission_resolve(string $role, bool $isSuper, string $key, ?bool $explicitRow, array $roleDefaults,
                               array $superDenies, array $superGrants, int $activeSuperCount): bool
{
    if ($key === 'view_only') { // a restriction: on only when ticked; never on a super admin
        if ($role === 'admin') {
            return !$isSuper && $explicitRow === true;
        }
        return $explicitRow !== null ? $explicitRow : in_array($key, $roleDefaults, true);
    }
    if ($role === 'admin') {
        if ($isSuper) {
            return true;
        }
        if (isset($superDenies[$key])) {
            return false; // a super admin switched it off for this administrator
        }
        if ($activeSuperCount > 0 && in_array($key, rh_super_only_permissions(), true)) {
            return isset($superGrants[$key]); // Tier S: off unless a super admin switched it on
        }
        return true;
    }
    if (in_array($key, rh_admin_only_permissions(), true)) {
        return false; // Tier A ceiling: never below administrator, whatever row exists
    }
    return $explicitRow !== null ? $explicitRow : in_array($key, $roleDefaults, true);
}

// ============================================
// SUPER ADMIN (owner 2026-11-11)
// ============================================
// A super admin is an admin_users row with role 'admin' AND is_super_admin = 1 (migration 080). The role stays 'admin',
// so every role === 'admin' check, seat count and last-admin guard keeps working and a super admin has everything an
// admin has. On top: they can limit an administrator's permissions, manage other super admins and set the flag.
// Before migration 080 runs the column is missing and nobody is a super admin (every read below fails closed to "no").

/**
 * The super-admin state of one account, cached for the request ($refresh re-reads it after a change).
 * 'account' = role admin with the flag set (active or not: used to PROTECT the account); 'active' = it is also active.
 * @return array{account:bool,active:bool}
 */
function rh_super_admin_info(int $user_id, bool $refresh = false): array
{
    global $pdo;
    static $cache = [];
    $none = ['account' => false, 'active' => false];
    if ($user_id <= 0 || !($pdo instanceof PDO)) {
        return $none;
    }
    if (!$refresh && isset($cache[$user_id])) {
        return $cache[$user_id];
    }
    $info = $none;
    try {
        $st = $pdo->prepare("SELECT role, is_active, is_super_admin FROM admin_users WHERE id = ?");
        $st->execute([$user_id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r && (string)$r['role'] === 'admin' && (int)$r['is_super_admin'] === 1) {
            $info = ['account' => true, 'active' => (int)$r['is_active'] === 1];
        }
    } catch (Throwable $e) {
        $info = $none; // column not there yet (migration 080): nobody is a super admin
    }
    return $cache[$user_id] = $info;
}

/** True when the user is an ACTIVE super admin: the test for using super-admin powers. Always re-read from the DB. */
function rh_is_super_admin(int $user_id): bool
{
    $i = rh_super_admin_info($user_id);
    return $i['account'] && $i['active'];
}

/** True when the account is a super admin (active or not): the test for protecting it from plain administrators. */
function rh_is_super_admin_account(int $user_id): bool
{
    return rh_super_admin_info($user_id)['account'];
}

/** Whether the is_super_admin column exists yet (migration 080). */
function rh_super_admin_column_ready(): bool
{
    global $pdo;
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo->query("SELECT is_super_admin FROM admin_users LIMIT 0");
            $ready = true;
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Active super admins, for the "last super admin" guard and the Tier S fallback. 0 before migration 080 or on error.
 * Cached for the request (permission checks can run it once per link); $refresh re-reads it (owner 2026-11-11).
 */
function rh_active_super_admin_count(bool $refresh = false): int
{
    global $pdo;
    static $count = null;
    if ($refresh || $count === null) {
        try {
            $count = (int)$pdo->query("SELECT COUNT(*) FROM admin_users WHERE role = 'admin' AND is_active = 1 AND is_super_admin = 1")->fetchColumn();
        } catch (Throwable $e) {
            $count = 0;
        }
    }
    return $count;
}

/**
 * True when administrators who are not super admins are held to Tier S and may not manage administrator accounts:
 * at least one active super admin exists (owner 2026-11-11). False = fallback: they keep everything, as before.
 */
function rh_super_admins_in_charge(): bool
{
    return rh_active_super_admin_count() > 0;
}

/** The role name to show for a user row (with role and is_super_admin), e.g. "Super Admin" or "Administrator". */
function rh_role_display_label(array $row): string
{
    if ((string)($row['role'] ?? '') === 'admin' && (int)($row['is_super_admin'] ?? 0) === 1) {
        return 'Super Admin';
    }
    $roles = getAllRoles();
    $role = (string)($row['role'] ?? '');
    return (string)($roles[$role]['label'] ?? ucfirst($role));
}

/**
 * An administrator's own permission settings, as a super admin left them. Only rows written by a super-admin account
 * count (granted_by), so old rows from before someone became an administrator never take anything away.
 * @return array{denies:array<string,bool>,grants:array<string,bool>,view_only:bool} denies = keys switched off;
 *         grants = keys switched on (owner 2026-11-11: only Tier S keys use them); view_only = "View only" ticked
 *         (any row: includes/view-only.php reads that row directly whoever wrote it).
 */
function rh_admin_permission_overrides(int $user_id, bool $refresh = false): array
{
    global $pdo;
    static $cache = [];
    if (!$refresh && isset($cache[$user_id])) {
        return $cache[$user_id];
    }
    $out = ['denies' => [], 'grants' => [], 'view_only' => false];
    try {
        $st = $pdo->prepare(
            "SELECT up.permission_key, up.is_granted FROM user_permissions up
               JOIN admin_users g ON g.id = up.granted_by
              WHERE up.user_id = ? AND g.role = 'admin' AND g.is_super_admin = 1"
        );
        $st->execute([$user_id]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $k = (string)$r['permission_key'];
            if ($k === 'view_only') {
                continue;
            }
            if ((int)$r['is_granted'] === 1) {
                $out['grants'][$k] = true;
            } else {
                $out['denies'][$k] = true;
            }
        }
    } catch (Throwable $e) {
        $out['denies'] = []; // no table / no column yet: administrators keep everything
        $out['grants'] = [];
    }
    try {
        $st = $pdo->prepare("SELECT is_granted FROM user_permissions WHERE user_id = ? AND permission_key = 'view_only'");
        $st->execute([$user_id]);
        $out['view_only'] = (int)$st->fetchColumn() === 1;
    } catch (Throwable $e) {
        $out['view_only'] = false;
    }
    return $cache[$user_id] = $out;
}

/**
 * Set or clear the super-admin flag. Only an active super admin may do it, never on their own account; setting it needs
 * the account to be an administrator already (callers set role 'admin' first). Logged as old -> new.
 */
function rh_set_super_admin_flag(int $user_id, bool $on, int $by): bool
{
    global $pdo;
    if ($user_id <= 0 || $user_id === $by || !rh_is_super_admin($by) || !rh_super_admin_column_ready()) {
        return false;
    }
    try {
        $st = $pdo->prepare("SELECT role, is_super_admin, username FROM admin_users WHERE id = ?");
        $st->execute([$user_id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || ($on && (string)$r['role'] !== 'admin')) {
            return false;
        }
        $was = (int)$r['is_super_admin'] === 1;
        if ($was !== $on) {
            $pdo->prepare("UPDATE admin_users SET is_super_admin = ? WHERE id = ?")->execute([$on ? 1 : 0, $user_id]);
            if ($on) {
                rh_clear_user_permission_rows($user_id); // a super admin carries no limits (nor "View only")
            }
            logActivity($by, 'super_admin_changed', "Super admin for user ID {$user_id} ({$r['username']}): "
                . ($was ? 'yes' : 'no') . ' -> ' . ($on ? 'yes' : 'no'));
        }
    } catch (Throwable $e) {
        error_log("Super admin flag error: " . $e->getMessage());
        return false;
    }
    rh_super_admin_info($user_id, true);
    rh_admin_permission_overrides($user_id, true);
    rh_active_super_admin_count(true);
    return true;
}

/**
 * A super admin's limits on an administrator, leaving out Tier S keys: those are off for every plain administrator by
 * default, so having them off is not a "limit" (owner 2026-11-11). key => true.
 */
function rh_admin_real_limits(array $overrides): array
{
    return array_diff_key($overrides['denies'] ?? [], array_flip(rh_super_only_permissions()));
}

/** True when a plain administrator has at least one permission switched off by a super admin (Tier S keys do not count). */
function rh_admin_has_limits(int $user_id): bool
{
    return $user_id > 0 && !rh_is_super_admin($user_id) && rh_admin_real_limits(rh_admin_permission_overrides($user_id)) !== [];
}

/**
 * Whether admin pages must remove the links this person cannot open (rhStripDeniedLinks). Everyone except a super admin
 * and, while no super admin exists, an administrator with no limits (owner 2026-11-11: once a super admin exists, plain
 * administrators no longer hold the Tier S pages, so their links are filtered too).
 */
function rh_links_need_filter(int $user_id, string $sessionRole): bool
{
    if ($user_id <= 0) {
        return false;
    }
    if ($sessionRole !== 'admin') {
        return true;
    }
    if (rh_is_super_admin($user_id)) {
        return false;
    }
    return rh_super_admins_in_charge() || rh_admin_has_limits($user_id);
}

/**
 * True when the account is an administrator with at least one limit from a super admin. Only a super admin may change
 * such an account's role (a role change wipes the rows), and such an administrator may not make anyone an administrator.
 */
function rh_admin_is_limited(int $user_id): bool
{
    global $pdo;
    try {
        $st = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
        $st->execute([$user_id]);
        if ((string)$st->fetchColumn() !== 'admin') {
            return false;
        }
    } catch (Throwable $e) {
        return false;
    }
    return rh_admin_has_limits($user_id);
}

/**
 * Remove a person's own permission rows. Used when someone becomes an administrator, so nothing set for their old role
 * can later count as a super admin's limit on them.
 */
function rh_clear_user_permission_rows(int $user_id): void
{
    global $pdo;
    try {
        $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$user_id]);
    } catch (PDOException $e) {
        error_log("Clear permissions error: " . $e->getMessage());
    }
    rh_admin_permission_overrides($user_id, true);
}

/**
 * Check if a user has a specific permission
 * Super admins have every permission. Administrators have every permission except any a super admin switched off.
 */
function hasPermission(int $user_id, string $permission_key)
{
    global $pdo;

    // Validate permission key exists
    $all_permissions = getAllPermissions();
    if (!isset($all_permissions[$permission_key])) {
        error_log("Invalid permission key: {$permission_key}");
        return false;
    }

    try {
        // Get user role and status
        $stmt = $pdo->prepare("SELECT role, is_active FROM admin_users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !$user['is_active']) {
            return false;
        }

        $role = (string)$user['role'];

        // Tiers (owner 2026-11-11): one rule in rh_permission_resolve(). Super admins: everything. Administrators:
        // everything except a super admin's limits and, while a super admin exists, Tier S keys not switched on for them.
        // "View only" is a restriction, on only when ticked (includes/view-only.php enforces it).
        if ($role === 'admin') {
            $isSuper = rh_is_super_admin($user_id);
            $ov = $isSuper ? ['denies' => [], 'grants' => [], 'view_only' => false] : rh_admin_permission_overrides($user_id);
            $superCount = (!$isSuper && in_array($permission_key, rh_super_only_permissions(), true)) ? rh_active_super_admin_count() : 0;
            return rh_permission_resolve('admin', $isSuper, $permission_key, $ov['view_only'], [], $ov['denies'], $ov['grants'], $superCount);
        }

        // Tier A ceiling: no saved row can give a non-administrator these.
        if (in_array($permission_key, rh_admin_only_permissions(), true)) {
            return false;
        }

        // Check user_permissions table for explicit grant/deny
        $explicit = null;
        try {
            $stmt = $pdo->prepare("
                SELECT is_granted FROM user_permissions
                WHERE user_id = ? AND permission_key = ?
            ");
            $stmt->execute([$user_id, $permission_key]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result !== false) {
                $explicit = (bool)$result['is_granted'];
            }
        } catch (PDOException $e) {
            // Table doesn't exist yet - fall through to role defaults
        }

        // No explicit permission set - use role defaults
        return rh_permission_resolve($role, false, $permission_key, $explicit, getDefaultPermissionsForRole($role), [], [], 0);
    } catch (PDOException $e) {
        error_log("Permission check error: " . $e->getMessage());
        return false;
    }
}

/**
 * Check if user has ANY of the specified permissions
 */
function hasAnyPermission(int $user_id, array $permission_keys)
{
    foreach ($permission_keys as $perm) {
        if (hasPermission($user_id, $perm)) {
            return true;
        }
    }
    return false;
}

/**
 * Check if user has ALL of the specified permissions
 */
function hasAllPermissions(int $user_id, array $permission_keys)
{
    foreach ($permission_keys as $perm) {
        if (!hasPermission($user_id, $perm)) {
            return false;
        }
    }
    return true;
}

/**
 * Get all permissions for a specific user
 * Returns array of permission_key => is_granted
 */
function getUserPermissions(int $user_id)
{
    global $pdo;
    $all_permissions = getAllPermissions();
    $result = [];

    try {
        // Get user role
        $stmt = $pdo->prepare("SELECT role, is_active FROM admin_users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || !$user['is_active']) {
            // Return empty permissions for inactive/non-existent users
            foreach ($all_permissions as $key => $info) {
                $result[$key] = false;
            }
            return $result;
        }

        $role = (string)$user['role'];

        // Administrators: the same rule as hasPermission (rh_permission_resolve, owner 2026-11-11).
        if ($role === 'admin') {
            $isSuper = rh_is_super_admin($user_id);
            $ov = $isSuper ? ['denies' => [], 'grants' => [], 'view_only' => false] : rh_admin_permission_overrides($user_id);
            $superCount = $isSuper ? 0 : rh_active_super_admin_count();
            foreach ($all_permissions as $key => $info) {
                $result[$key] = rh_permission_resolve('admin', $isSuper, (string)$key, $ov['view_only'], [], $ov['denies'], $ov['grants'], $superCount);
            }
            return $result;
        }

        // Get explicit permissions (table may not exist yet)
        $explicit = [];
        try {
            $stmt = $pdo->prepare("SELECT permission_key, is_granted FROM user_permissions WHERE user_id = ?");
            $stmt->execute([$user_id]);
            $explicit = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (PDOException $e) {
            // Table doesn't exist yet - use role defaults only
        }

        // Get role defaults
        $defaults = getDefaultPermissionsForRole($role);

        // Merge: explicit overrides defaults, under the Tier A ceiling (rh_permission_resolve, owner 2026-11-11)
        foreach ($all_permissions as $key => $info) {
            $result[$key] = rh_permission_resolve($role, false, (string)$key,
                isset($explicit[$key]) ? (bool)$explicit[$key] : null, $defaults, [], [], 0);
        }
    } catch (PDOException $e) {
        error_log("Get permissions error: " . $e->getMessage());
        $defaults = getDefaultPermissionsForRole('viewer');
        foreach ($all_permissions as $key => $info) {
            $result[$key] = in_array($key, $defaults);
        }
    }

    return $result;
}

// ============================================
// PERMISSION MANAGEMENT FUNCTIONS
// ============================================

/**
 * Set permissions for a user
 * $permissions = ['bookings' => true, 'accounting' => false, ...]
 */
function setUserPermissions(int $user_id, array $permissions, ?int $granted_by = null)
{
    global $pdo;

    try {
        // Don't allow modifying admin permissions
        $stmt = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
        $stmt->execute([$user_id]);
        $role = $stmt->fetchColumn();

        if ($role === 'admin') {
            // Only an active super admin may limit an administrator, never another super admin (owner 2026-11-11).
            if ($granted_by === null || !rh_is_super_admin($granted_by) || rh_is_super_admin_account($user_id)) {
                return false;
            }
            return rh_set_admin_permissions($user_id, $permissions, $granted_by);
        }

        $stmt = $pdo->prepare("
            INSERT INTO user_permissions (user_id, permission_key, is_granted, granted_by)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE is_granted = VALUES(is_granted), granted_by = VALUES(granted_by), updated_at = NOW()
        ");

        // Tier A (owner 2026-11-11): never stored as granted for anyone below administrator (saved as off, which also
        // clears an older grant).
        $adminOnly = rh_admin_only_permissions();
        foreach ($permissions as $key => $granted) {
            if (in_array((string)$key, $adminOnly, true)) {
                $permissions[$key] = $granted = false;
            }
            $stmt->execute([$user_id, $key, $granted ? 1 : 0, $granted_by]);
        }

        // Log the permission change
        logPermissionChange($user_id, $permissions, $granted_by);

        return true;
    } catch (PDOException $e) {
        error_log("Set permissions error: " . $e->getMessage());
        return false;
    }
}

/**
 * Reset user permissions to role defaults
 */
function resetUserPermissionsToDefault(int $user_id, ?int $reset_by = null)
{
    global $pdo;

    try {
        // Get user role
        $stmt = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
        $stmt->execute([$user_id]);
        $role = $stmt->fetchColumn();

        if ($role === 'admin') {
            // A super admin may give an administrator back full access (removes every limit), never to a super admin.
            if ($reset_by === null || !rh_is_super_admin($reset_by) || rh_is_super_admin_account($user_id)) {
                return false;
            }
            $before = rh_admin_permission_overrides($user_id, true);
            rh_clear_user_permission_rows($user_id);
            $removed = array_keys($before['denies']);
            if ($before['view_only']) {
                $removed[] = 'view_only';
            }
            // Owner 2026-11-11: a reset also switches off any super-admin-only permission given to them.
            $grantsOff = array_values(array_intersect(array_keys($before['grants'] ?? []), rh_super_only_permissions()));
            logActivity($reset_by, 'admin_permissions_reset', "Reset administrator user ID {$user_id} to the usual administrator permissions"
                . ($removed ? ' (removed limits: ' . implode(', ', $removed) . ')' : ' (there were no limits)')
                . ($grantsOff ? ' (super-admin-only permissions switched off: ' . implode(', ', $grantsOff) . ')' : ''));
            return true;
        }

        // Delete all explicit permissions
        $stmt = $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?");
        $stmt->execute([$user_id]);

        // Log the reset
        if ($reset_by) {
            logActivity($reset_by, 'permissions_reset', "Reset permissions for user ID {$user_id} to role defaults");
        }

        return true;
    } catch (PDOException $e) {
        error_log("Reset permissions error: " . $e->getMessage());
        return false;
    }
}

/**
 * A super admin's permission settings for an administrator (caller has checked who may do it). Replaces every row the
 * administrator has, so nothing older survives, and logs each change as old -> new.
 */
function rh_set_admin_permissions(int $user_id, array $permissions, int $granted_by): bool
{
    global $pdo;
    $before = rh_admin_permission_overrides($user_id, true);
    $own = !$pdo->inTransaction();
    try {
        if ($own) {
            $pdo->beginTransaction();
        }
        $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$user_id]);
        $ins = $pdo->prepare("INSERT INTO user_permissions (user_id, permission_key, is_granted, granted_by) VALUES (?, ?, ?, ?)");
        $superOnly = rh_super_only_permissions();
        foreach ($permissions as $key => $granted) {
            // Tier S (owner 2026-11-11): off = no row (off by default), so it never counts as a limit; on = a grant row.
            if (!$granted && in_array((string)$key, $superOnly, true)) {
                continue;
            }
            $ins->execute([$user_id, (string)$key, $granted ? 1 : 0, $granted_by]);
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Set admin permissions error: " . $e->getMessage());
        return false;
    }
    $after = rh_admin_permission_overrides($user_id, true);
    $changes = [];
    // Same rule as hasPermission, so a Tier S key reads "off" until a super admin switches it on (owner 2026-11-11).
    $superCount = rh_active_super_admin_count();
    foreach (array_keys(getAllPermissions()) as $key) {
        $was = rh_permission_resolve('admin', false, (string)$key, $before['view_only'], [], $before['denies'], $before['grants'], $superCount);
        $now = rh_permission_resolve('admin', false, (string)$key, $after['view_only'], [], $after['denies'], $after['grants'], $superCount);
        if ($was !== $now) {
            $changes[] = $key . ' ' . ($was ? 'on' : 'off') . ' -> ' . ($now ? 'on' : 'off');
        }
    }
    logActivity($granted_by, 'admin_permissions_changed', "Super admin changed the permissions of administrator user ID {$user_id}: "
        . ($changes ? implode(', ', $changes) : 'no change'));
    return true;
}

/**
 * Log permission changes for audit trail
 */
function logPermissionChange(int $user_id, array $permissions, ?int $changed_by)
{
    if (!$changed_by) return;

    $granted = array_keys(array_filter($permissions));
    $revoked = array_keys(array_filter($permissions, function (mixed $v) {
        return !$v;
    }));

    $details = [];
    if (!empty($granted)) $details[] = "Granted: " . implode(', ', $granted);
    if (!empty($revoked)) $details[] = "Revoked: " . implode(', ', $revoked);

    logActivity($changed_by, 'permissions_changed', "Updated permissions for user ID {$user_id}: " . implode('; ', $details));
}

/**
 * Log activity to admin_activity_log
 */
function logActivity(int $user_id, string $action, string $details = '')
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("
            INSERT INTO admin_activity_log (user_id, action, details, ip_address, created_at)
            VALUES (?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $user_id,
            $action,
            $details,
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
    } catch (PDOException $e) {
        error_log("Activity log error: " . $e->getMessage());
    }
}

// ============================================
// ACCESS CONTROL FUNCTIONS
// ============================================

/**
 * "Block Rooms": taking rooms off sale. Needed to create/remove blocked dates and to set a room to
 * Maintenance or Out of Order. The page's own permission still decides who can open the page.
 */
function rhCanBlockRooms(int $user_id): bool
{
    return $user_id > 0 && hasPermission($user_id, 'block_rooms');
}

/** Room statuses that take a room off sale (these need the Block Rooms permission). */
function rhStatusBlocksRoom(string $status): bool
{
    return in_array($status, ['maintenance', 'out_of_order'], true);
}

/** Tooltip for a control hidden/disabled because the user lacks Block Rooms. */
function rhBlockRoomsTooltip(): string
{
    return 'Needs the Block Rooms permission';
}

/** Message when the server refuses a block action. */
function rhBlockRoomsDeniedMessage(): string
{
    return 'You need the Block Rooms permission to do this. Ask a manager to do it or to give you the permission.';
}

/**
 * Check if current page requires permission and redirect if not allowed
 */
function requirePermission(string $permission_key)
{
    if (!isset($_SESSION['admin_user_id'])) {
        header('Location: login.php');
        exit;
    }

    if (!hasPermission($_SESSION['admin_user_id'], $permission_key)) {
        rhDenyAndRedirectHome(
            (int)$_SESSION['admin_user_id'],
            (string)($_SESSION['admin_role'] ?? ''),
            basename($_SERVER['PHP_SELF'] ?? '')
        );
    }
}

/**
 * Map a page filename to its permission key
 */
function getPermissionForPage(string $page)
{
    $map = [
        'dashboard.php' => 'dashboard',
        'bookings.php' => 'bookings',
        'booking-details.php' => 'bookings',
        'create-booking.php' => 'create_booking',
        'tentative-bookings.php' => 'bookings',
        'calendar.php' => 'calendar',
        'blocked-dates.php' => 'blocked_dates',
        'room-management.php' => 'rooms',
        'individual-rooms.php' => 'individual_rooms',
        'room-dashboard.php' => 'room_dashboard',
        'room-maintenance.php' => 'room_maintenance',
        'housekeeping.php' => 'housekeeping',
        'gallery-management.php' => 'gallery',
        'media-management.php' => 'media_management',
        'conference-management.php' => 'conference',
        'conference-packages.php' => 'conference',
        'gym-packages.php' => 'gym_packages',
        'gym-inquiries.php' => 'gym',
        'gym-management.php' => 'gym_packages',
        'menu-management.php' => 'menu',
        'stock-dashboard.php' => 'stock_dashboard',
        'stock-ingredients.php' => 'stock_management',
        'stock-recipes.php' => 'stock_management',
        'stock-batches.php' => 'stock_batches',
        'stock-orders.php' => 'stock_orders',
        'stock-receipt.php' => 'stock_orders',
        'order-lifecycle.php' => 'stock_orders',
        'station-settings.php' => 'stock_management',
        'printers.php' => 'printers_manage',
        'restaurant-tables.php' => 'stock_management',
        'deals.php' => 'stock_management',
        'pos.php' => 'pos_till',
        'kds.php' => 'kds_view',
        'bds.php' => 'bds_view',
        'cds.php' => 'cds_view',
        'kds-report.php' => 'kds_reports',
        'room-service-dashboard.php' => 'room_service_view',
        'stock-count.php' => 'stock_count',
        'stock-wastage.php' => 'stock_wastage',
        'stock-reports.php' => 'stock_reports',
        'stock-budget.php' => 'stock_budget',
        'events-management.php' => 'events',
        'events-inquiries.php' => 'events_bookings',
        'reviews.php' => 'reviews',
        'contact-inquiries.php' => 'contact',
        'accounting-dashboard.php' => 'accounting',
        'payments.php' => 'payments',
        'payment-details.php' => 'payments',
        'receipts.php' => 'receipts',
        'ajax-receipt.php' => 'receipts', // email/WhatsApp a receipt
        'invoices.php' => 'invoices',
        'credit-notes.php' => 'invoices',
        'billing-accounts.php' => 'company_accounts',
        'payment-add.php' => 'payment_add',
        'charge-add.php' => 'edit_booking', // Add charge (group bookings Ship B2); checked-out rooms also need correct_stay_after_checkout
        'payment-refund.php' => 'refund_payment',
        'edit-booking.php' => 'edit_booking',
        'reports.php' => 'reports',
        'end-of-day-report.php' => 'reports',
        'offline-log.php' => 'offline_log_view',
        'system-logs.php' => 'system_logs',
        'visitor-analytics.php' => 'visitor_analytics',
        'pos-accounting.php' => 'pos_accounting',
        'shift-close-report.php' => 'pos_accounting',
        'pos-drift-report.php' => 'pos_accounting',
        'quotations.php' => 'create_booking',
        'gym-members.php' => 'gym',
        'gym-checkin.php' => 'gym_checkin',
        'gym-schedule.php' => 'gym',
        'gym-reports.php' => 'gym_reports',
        'section-headers-management.php' => 'section_headers',
        'footer-management.php'         => 'footer_management',
        'booking-settings.php' => 'booking_settings',
        'module-settings.php'  => 'module_settings',
        'rate-plans.php'       => 'booking_settings',
        'automated-emails.php' => 'booking_settings',
        'packages.php'         => 'booking_settings',
        'stock-barcode-receive.php' => 'stock_management',
        'page-management.php' => 'pages',
        'cache-management.php' => 'cache',
        'backup-management.php' => 'backup_management',
        'api-keys.php' => 'api_keys',
        'whatsapp-settings.php' => 'whatsapp_settings',
        'facebook-settings.php' => 'facebook_settings',
        'ai-settings.php' => 'ai_settings',
        'ai-usage.php' => 'ai_usage_view',          // Assistant usage dashboard (Phase 5)
        'ai-chat.php' => 'ai_assistant_use',       // admin/api/ai-chat.php (Assistant, Phase 2)
        'ai-action.php' => 'ai_assistant_actions', // admin/api/ai-action.php (Assistant, Phase 2)
        'data-import.php' => 'data_import',        // Import page (Phase 1b-UI); also needs stock_management for the stock target
        'stock-clear.php' => 'data_reset',         // Clear Stock Data (administrator role only); also opens for stock_wipe_all (getAlternatePermissionsForPage)
        'licence.php' => 'licence',                // Licence status (administrator role only)
        'user-management.php' => 'user_management',
        'process-checkin.php' => 'bookings',
        // Unmapped before: reachable by any signed-in user by URL. Keys match the nav entries in admin-header.php.
        'stock-suppliers.php' => 'stock_management',
        'purchase-orders.php' => 'stock_management',
        'stock-reorder.php' => 'stock_management',
        'stock-cost-fix.php' => 'stock_management', // Fix crate prices (owner 2026-11-17): the same permission as editing stock items
        'stock-to-menu.php' => 'menu',             // Put stock items on the drinks menu (owner 2026-11-22): it writes the drinks menu, so Menu Management's permission
        'gym-classes.php' => 'gym',
    ];

    return $map[$page] ?? null;
}

/**
 * Other permissions that also open a page (any one is enough), on top of getPermissionForPage(). Kept separate so
 * getPermissionForPage() keeps returning one key for every caller. The page itself still checks each action.
 * Owner 2026-11-16: Clear Stock Data opens for stock_wipe_all too, for its "Wipe all stock" section only.
 */
function getAlternatePermissionsForPage(string $page): array
{
    $map = [
        'stock-clear.php' => ['stock_wipe_all'],
    ];
    return $map[$page] ?? [];
}

/** True when the user holds the page's permission or one of its alternates (true when the page is unmapped). */
function rhHasPagePermission(int $user_id, string $page): bool
{
    $perm = getPermissionForPage($page);
    if ($perm === null || hasPermission($user_id, $perm)) {
        return true;
    }
    foreach (getAlternatePermissionsForPage($page) as $alt) {
        if (hasPermission($user_id, $alt)) {
            return true;
        }
    }
    return false;
}

/**
 * Map a page filename to the module key(s) that must be enabled to access it.
 * Returns null when the page isn't gated by any module (always available).
 * Returns a string for a single required module, or an array when more than
 * one module key must all be enabled (e.g. a station page needs 'pos' AND
 * its own station sub-module).
 * Kept in sync with the moduleKey column in admin-header.php's $_nav_groups.
 */
function getModuleForPage(string $page)
{
    $map = [
        'bookings.php' => 'bookings',
        'booking-details.php' => 'bookings',
        'create-booking.php' => 'bookings',
        'edit-booking.php' => 'bookings',
        'tentative-bookings.php' => 'bookings',
        'process-checkin.php' => 'bookings',
        // Unmapped before: reachable by any signed-in user by URL. Keys match the nav entries in admin-header.php.
        'stock-suppliers.php' => 'stock_management',
        'purchase-orders.php' => 'stock_management',
        'stock-reorder.php' => 'stock_management',
        'gym-classes.php' => 'gym',
        'calendar.php' => 'bookings',
        'blocked-dates.php' => 'bookings',
        'rate-plans.php' => 'bookings',
        'packages.php' => 'bookings',
        'room-management.php' => 'bookings',
        'individual-rooms.php' => 'bookings',
        'room-maintenance.php' => 'bookings',
        'room-dashboard.php' => 'bookings',
        'housekeeping.php' => 'housekeeping',
        'pos.php' => 'pos',
        'menu-management.php' => 'pos',
        'kds-report.php' => ['pos', 'restaurant_page'],
        'station-settings.php' => ['pos', 'restaurant_page'],
        'printers.php' => 'pos',
        'deals.php' => 'pos',
        'offline-log.php' => 'pos',
        'kds.php' => ['pos', 'station_kds'],
        'bds.php' => ['pos', 'station_bds'],
        'cds.php' => ['pos', 'station_cds'],
        'room-service-dashboard.php' => ['pos', 'station_room_service'],
        'stock-dashboard.php' => 'stock',
        'stock-ingredients.php' => 'stock',
        'stock-recipes.php' => ['stock', 'restaurant_page'],
        'stock-batches.php' => 'stock',
        'stock-orders.php' => 'stock',
        'stock-receipt.php' => 'stock',
        'order-lifecycle.php' => 'stock',
        'restaurant-tables.php' => ['stock', 'restaurant_page'],
        'stock-barcode-receive.php' => 'stock',
        'stock-count.php' => 'stock',
        'stock-wastage.php' => 'stock',
        'stock-reports.php' => 'stock',
        'stock-budget.php' => 'stock',
        'conference-management.php' => 'conference',
        'conference-packages.php' => 'conference',
        'gym-management.php' => 'gym',
        'gym-packages.php' => 'gym',
        'gym-inquiries.php' => 'gym',
        'gallery-management.php' => 'website_cms',
        'media-management.php' => 'website_cms',
        'events-management.php' => ['website_cms', 'events'],
        'events-inquiries.php' => ['website_cms', 'events'],
        'reviews.php' => 'website_cms',
        'contact-inquiries.php' => 'website_cms',
        'footer-management.php' => 'website_cms',
        'page-management.php' => 'website_cms',
        'section-headers-management.php' => 'website_cms',
        'accounting-dashboard.php' => 'finance',
        'pos-accounting.php' => ['finance', 'pos'],
        'shift-close-report.php' => ['finance', 'pos'],
        'pos-drift-report.php' => ['finance', 'pos'],
        'payments.php' => 'finance',
        'payment-details.php' => 'finance',
        'payment-refund.php' => 'finance',
        'payment-add.php' => 'finance',
        'charge-add.php' => 'finance',
        'receipts.php' => 'finance',
        'invoices.php' => ['finance', 'billing'],
        'credit-notes.php' => ['finance', 'advance_booking'],
        'billing-accounts.php' => 'finance',
        'quotations.php' => ['finance', 'billing'],
        'gym-members.php' => 'gym',
        'gym-checkin.php' => 'gym',
        'gym-schedule.php' => 'gym',
        'gym-reports.php' => 'gym',
        'reports.php' => 'finance',
        'end-of-day-report.php' => 'finance',

        // ── Gaps closed 2026-09-02 ────────────────────────────────────────
        // These pages belong to a gated module but were absent from the map,
        // so they stayed reachable by direct URL when that module was off —
        // the nav link disappeared but the page did not. Every other page of
        // each module was already mapped; these were simply missed.
        'gym-classes.php' => 'gym',
        'purchase-orders.php' => 'stock',
        'stock-reorder.php' => 'stock',
        'stock-cost-fix.php' => 'stock',
        'stock-to-menu.php' => ['pos', 'stock'], // Put stock items on the drinks menu: the menu (pos) and stock both
        'stock-suppliers.php' => 'stock',
        'data-import.php' => 'stock', // Import (stock lists); it also checks rh_import_enabled(), which is fail-closed
        'stock-clear.php' => 'stock', // Clear Stock Data
        // enabled_modules describes website_cms as "Gallery, pages, deals,
        // reviews, social settings" — the social integrations and site
        // analytics belong to it on the module's own definition.
        'facebook-settings.php' => 'website_cms',
        'whatsapp-settings.php' => 'website_cms',
        'visitor-analytics.php' => 'website_cms',
        // Assistant endpoints follow the ai_assistant module. They also check rh_ai_enabled()
        // (includes/ai/ai-core.php), which is fail-closed; moduleEnabled() alone fails open.
        'ai-chat.php' => 'ai_assistant',
        'ai-action.php' => 'ai_assistant',

        // DELIBERATELY NOT MAPPED — do not "complete" this list without a decision:
        //   booking-settings.php — looks like a 'bookings' page, but it is also the
        //     ONLY page that edits SMTP/email settings (updateEmailSetting is called
        //     nowhere else). Gating it behind 'bookings' would lock an operator out
        //     of all email configuration whenever bookings is disabled.
        //   dashboard, login, logout, index, admin-init, manifest, change/forgot/
        //     reset-password, module-settings, system-logs, api-keys, user-management,
        //     backup-management, cache-management, ajax-receipt, video-upload-handler
        //     — platform pages that must stay reachable regardless of module state
        //     (module-settings especially: it is how a disabled module gets re-enabled).
        //   ai-settings.php — same reason: it holds the Assistant's master switch.
    ];

    return $map[$page] ?? null;
}

/**
 * The 'pos' module is on for any till-based business (retail, gym snack bar,
 * supermarket checkout) — but some pages are meaningful only when there's an
 * actual food/beverage service (dine-in tables, recipes/food-cost, station
 * hours, station production reports). Those pages use this synthetic
 * "restaurant_page" key instead of/alongside 'pos' — checked here rather
 * than via moduleEnabled() since it's driven by isRestaurantEnabled(),
 * not the enabled_modules table.
 */
function rh_module_key_enabled(string $key): bool
{
    if ($key === 'restaurant_page') {
        return function_exists('isRestaurantEnabled') && isRestaurantEnabled();
    }
    if ($key === 'events') {
        // Events is preset-scoped via the events_page front_end flag
        // (events_system_enabled setting): hotels/conference/gym run events,
        // supermarket/retail/bar do not.
        return function_exists('isEventsEnabled') && isEventsEnabled();
    }
    if ($key === 'advance_booking') {
        // Accounts-receivable businesses (rooms, conferences, gym memberships): deposits,
        // balances due, credit notes. A gym account that is overpaid or cancelled with
        // money paid issues/owes a credit note, so Credit Notes must stay reachable there
        // (the money owed back must be visible). A supermarket, retail shop or bar refunds
        // at source (POS refund) instead.
        if (!function_exists('moduleEnabled')) {
            return true;
        }
        return moduleEnabled('bookings') || moduleEnabled('conference') || moduleEnabled('gym');
    }
    if ($key === 'billing') {
        // "Billing businesses" — anyone who invoices/quotes a named client in
        // advance: rooms, conferences, gym memberships. Pure till businesses
        // (supermarket, retail, bar/restaurant) sell at the point of sale:
        // receipts + POS refunds, no invoice/quotation register. Events is
        // deliberately excluded: the events feature is preset-independent
        // (rides the legacy setting, on for every preset), and its per-booking
        // invoice/quotation actions live inside events-inquiries.php itself —
        // counting it here would put the invoice register back on every
        // supermarket.
        if (!function_exists('moduleEnabled')) {
            return true;
        }
        return moduleEnabled('bookings') || moduleEnabled('conference') || moduleEnabled('gym');
    }
    return function_exists('moduleEnabled') && moduleEnabled($key);
}

/**
 * JSON endpoints follow their page's module: when the module that owns $page is switched off, a
 * non-admin gets a 403 from the endpoint too (same rule as the page gate in admin-init.php), so the
 * feature cannot be reached by calling the endpoint directly. Admins are never blocked, as on pages.
 */
function rhApiModuleGate(string $page): void
{
    $module = getModuleForPage($page);
    if ($module === null) {
        return;
    }
    $isAdmin = (string)($_SESSION['admin_role'] ?? '') === 'admin';
    foreach ((is_array($module) ? $module : [$module]) as $moduleKey) {
        // Admins pass a module switched off here, never one the licence leaves out (owner 2026-11-10).
        $on = $isAdmin ? rh_module_licence_allows((string)$moduleKey) : rh_module_key_enabled((string)$moduleKey);
        if (!$on) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'error' => 'This feature is switched off in Modules.']);
            exit;
        }
    }
}

/**
 * True when at least one of the given pages has all of its modules switched on (admins are never blocked; a page
 * with no module counts as on). For JSON endpoints that a second surface also calls, e.g. api/cancel-order.php.
 * The caller still has to hold the endpoint's own permissions.
 */
function rhModuleAllowsAnyPage(array $pages, string $role): bool
{
    foreach ($pages as $page) {
        $module = getModuleForPage((string)$page);
        if ($module === null) {
            return true;
        }
        $allOn = true;
        foreach ((is_array($module) ? $module : [$module]) as $moduleKey) {
            // Admins pass a module switched off here, never one the licence leaves out (owner 2026-11-10).
            $on = $role === 'admin' ? rh_module_licence_allows((string)$moduleKey) : rh_module_key_enabled((string)$moduleKey);
            if (!$on) {
                $allOn = false;
                break;
            }
        }
        if ($allOn) {
            return true;
        }
    }
    return false;
}

/**
 * Get all permission keys whose pages belong to the given module.
 * Inverse of getModuleForPage() — used to work out which permissions
 * (and therefore which users) are affected when a module is disabled.
 */
function getPermissionsForModule(string $module): array
{
    $matches = [];
    foreach (getAllPermissions() as $permKey => $info) {
        $page = $info['page'] ?? '';
        if ($page === '') {
            continue;
        }
        $requiredModule = getModuleForPage($page);
        if ($requiredModule === null) {
            continue;
        }
        $requiredModuleKeys = is_array($requiredModule) ? $requiredModule : [$requiredModule];
        if (in_array($module, $requiredModuleKeys, true)) {
            $matches[] = $permKey;
        }
    }
    return $matches;
}

// ============================================
// NAVIGATION HELPERS
// ============================================

/**
 * Get the allowed navigation items for a user
 * Returns filtered array of nav items the user can access
 */
function getNavItemsForUser(int $user_id)
{
    $permissions = getUserPermissions($user_id);
    $all_permissions = getAllPermissions();
    $nav_items = [];

    foreach ($all_permissions as $key => $info) {
        if (isset($permissions[$key]) && $permissions[$key]) {
            $nav_items[] = [
                'key' => $key,
                'label' => $info['label'],
                'icon' => $info['icon'],
                'page' => $info['page'],
                'category' => $info['category']
            ];
        }
    }

    return $nav_items;
}

/**
 * Get navigation categories for organizing menu
 */
function getNavCategories()
{
    return [
        'Core' => ['order' => 1, 'icon' => 'fa-home'],
        'Reservations' => ['order' => 2, 'icon' => 'fa-calendar-check'],
        'Guest Services' => ['order' => 3, 'icon' => 'fa-concierge-bell'],
        'Property' => ['order' => 4, 'icon' => 'fa-building'],
        'Content' => ['order' => 5, 'icon' => 'fa-file-alt'],
        'Restaurant & Stock' => ['order' => 6, 'icon' => 'fa-boxes'],
        'Stations' => ['order' => 7, 'icon' => 'fa-display'],
        'Finance' => ['order' => 8, 'icon' => 'fa-dollar-sign'],
        'Dashboard figures' => ['order' => 8, 'icon' => 'fa-chart-pie'], // owner 2026-11-11: money cards on the Dashboard
        'System' => ['order' => 9, 'icon' => 'fa-server'],
        'Settings' => ['order' => 10, 'icon' => 'fa-cog'],
        'Assistant' => ['order' => 10, 'icon' => 'fa-comments'],
        'Administration' => ['order' => 11, 'icon' => 'fa-shield-alt']
    ];
}

// ============================================
// USER ROLE HELPERS
// ============================================

/**
 * Check if a user's role level is at least a certain level
 */
function hasRoleLevel(int $user_id, int $minimum_level)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
        $stmt->execute([$user_id]);
        $role = $stmt->fetchColumn();

        $roles = getAllRoles();
        if (!isset($roles[$role])) {
            return false;
        }

        return $roles[$role]['level'] >= $minimum_level;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Get user's role information
 */
function getUserRole(int $user_id)
{
    global $pdo;

    try {
        $stmt = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
        $stmt->execute([$user_id]);
        $role = $stmt->fetchColumn();

        $roles = getAllRoles();
        return $roles[$role] ?? null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Check if current user can manage target user
 * (based on role levels)
 */
function canManageUser(int $manager_id, int $target_id)
{
    global $pdo;

    // Can't manage yourself
    if ($manager_id == $target_id) {
        return false;
    }

    try {
        $stmt = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
        $stmt->execute([$manager_id]);
        $manager_role = $stmt->fetchColumn();

        $stmt->execute([$target_id]);
        $target_role = $stmt->fetchColumn();

        $roles = getAllRoles();

        // Super admins manage everyone else. Plain admins (owner 2026-11-11) manage non-administrator staff only while a
        // super admin exists; with none (fallback) they manage everyone except a super-admin account, as before.
        if ($manager_role === 'admin') {
            if (rh_is_super_admin($manager_id)) {
                return true;
            }
            if ($target_role === 'admin' && rh_super_admins_in_charge()) {
                return false;
            }
            return !rh_is_super_admin_account($target_id);
        }

        // Check role levels
        $manager_level = $roles[$manager_role]['level'] ?? 0;
        $target_level = $roles[$target_role]['level'] ?? 0;

        return $manager_level > $target_level;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Get count of users by role
 */
function getUserCountByRole()
{
    global $pdo;

    try {
        // People deleted from the licence panel (includes/licence-staff.php, owner 2026-12-04) are never counted.
        $removed = function_exists('rh_licence_staff_removed_ids') ? rh_licence_staff_removed_ids($pdo) : [];
        $stmt = $pdo->prepare("
            SELECT role, COUNT(*) as count
            FROM admin_users
            WHERE is_active = 1" . ($removed ? ' AND id NOT IN (' . implode(',', array_fill(0, count($removed), '?')) . ')' : '') . "
            GROUP BY role
        ");
        $stmt->execute(array_values($removed));
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        return [];
    }
}

// ============================================
// PAGE ACCESS, HOME PAGE AND LINK VISIBILITY
// ============================================
// Admin-portal access is the `dashboard` permission. A user without it works
// only in station screens (POS, KDS/BDS/CDS, room service), so nothing should
// link or redirect them into the portal. These helpers are the one place that
// decides it, from permissions, never from the role name.

/**
 * Pages a user without admin-portal access may still be sent to: the station
 * screens and the station-side pages they open (receipts, order timelines,
 * the station report, changing their own password).
 */
function rhStationSidePages(): array
{
    return [
        'pos.php', 'kds.php', 'bds.php', 'cds.php', 'room-service-dashboard.php',
        'kds-report.php', 'stock-receipt.php', 'order-lifecycle.php', 'change-password.php',
    ];
}

/**
 * Whether the user may open $page: its permission (if it has one) and, for
 * everyone but admins, the module the page belongs to. Mirrors admin-init.php.
 */
function rhCanOpenPage(int $user_id, string $page): bool
{
    global $pdo;
    static $cache = [];
    $key = $user_id . '|' . $page;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }

    $ok = true;
    if (!rhHasPagePermission($user_id, $page)) {
        $ok = false;
    }

    if ($ok) {
        $module = getModuleForPage($page);
        if ($module !== null) {
            $role = '';
            try {
                $st = $pdo->prepare("SELECT role FROM admin_users WHERE id = ?");
                $st->execute([$user_id]);
                $role = (string)$st->fetchColumn();
            } catch (Throwable $e) {
                $role = '';
            }
            if ($role !== 'admin') {
                foreach ((is_array($module) ? $module : [$module]) as $mk) {
                    if (!rh_module_key_enabled((string)$mk)) {
                        $ok = false;
                        break;
                    }
                }
            }
        }
    }

    return $cache[$key] = $ok;
}

/**
 * Permission keys that belong to the station family (POS till, KDS/BDS/CDS,
 * room service, Orders & Tabs). A user holding only these works at a station;
 * holding anything else (bookings, stock, money, gym...) makes them an
 * admin-portal user even without the Dashboard permission.
 */
function rhStationPermissionKeys(): array
{
    return [
        'pos_till', 'pos_take_payment', 'pos_float', 'pos_discount', 'pos_86', 'pos_refund',
        'pos_force_serve', 'pos_all_tabs', 'pos_void', 'pos_delete_order', 'pos_stations_overview',
        'pos_shift_override', 'restaurant_table_settle', 'kds_view', 'bds_view', 'cds_view',
        'kds_reports', 'room_service_view', 'room_service_manage', 'stock_orders', 'offline_log_view',
        'dashboard',
    ];
}

/**
 * Admin-portal access: the Dashboard permission, or any other openable page
 * outside the station family (so a receptionist given only Bookings is not
 * locked out of the menu just because Dashboard was not ticked).
 */
function rhHasAdminPortal(int $user_id): bool
{
    static $cache = [];
    if (array_key_exists($user_id, $cache)) {
        return $cache[$user_id];
    }
    if (rhCanOpenPage($user_id, 'dashboard.php')) {
        return $cache[$user_id] = true;
    }
    $family = rhStationPermissionKeys();
    $all = getAllPermissions();
    foreach (getUserPermissions($user_id) as $key => $granted) {
        if (!$granted || in_array($key, $family, true)) {
            continue;
        }
        $page = (string)($all[$key]['page'] ?? '');
        if ($page !== '' && rhCanOpenPage($user_id, $page)) {
            return $cache[$user_id] = true;
        }
    }
    return $cache[$user_id] = false;
}

/**
 * Whether to show the user a link to $page: they can open it, and it is a
 * station-side page unless they have admin-portal access.
 */
function rhCanLinkTo(int $user_id, string $page): bool
{
    if (!rhCanOpenPage($user_id, $page)) {
        return false;
    }
    return in_array($page, rhStationSidePages(), true) || rhHasAdminPortal($user_id);
}

/**
 * The user's landing page, from what they can actually open: their role's own
 * station first, then the dashboard, then any station screen. Null when they
 * can open none of them.
 */
function rhUserHomePage(int $user_id, string $role = ''): ?string
{
    $roleHome = [
        'restaurant_staff' => 'pos.php',
        'chef'             => 'kds.php',
        'bar_staff'        => 'bds.php',
        'coffee_staff'     => 'cds.php',
        'room_service'     => 'room-service-dashboard.php',
    ][$role] ?? null;

    $candidates = array_unique(array_filter([
        $roleHome, 'dashboard.php', 'pos.php', 'kds.php', 'bds.php', 'cds.php', 'room-service-dashboard.php',
    ]));
    foreach ($candidates as $page) {
        if (rhCanOpenPage($user_id, $page)) {
            return $page;
        }
    }

    // No dashboard and no station: the first menu page they can open, in menu order.
    if (rhHasAdminPortal($user_id)) {
        if (!function_exists('rh_admin_nav_groups')) {
            require_once __DIR__ . '/admin-nav-items.php';
        }
        foreach (rh_admin_nav_groups() as $items) {
            foreach ($items as $it) {
                $page = (string)($it[0] ?? '');
                if ($page === '' || str_starts_with($page, '../') || $page === 'dashboard.php') {
                    continue;
                }
                $needs = $it[3] ?? null;
                if ($needs !== null && !hasPermission($user_id, (string)$needs)) {
                    continue;
                }
                if (rhCanOpenPage($user_id, $page)) {
                    return $page;
                }
            }
        }
    }
    return null;
}

/**
 * Send a user who may not see the current page to their own home page — never
 * to an admin dashboard they cannot open. When they have no home, or are
 * already on it, render a no-access page instead of looping.
 */
function rhDenyAndRedirectHome(int $user_id, string $role, string $current_page, string $error = 'access_denied'): void
{
    $GLOBALS['rh_sa_refused'] = true; // staff activity hook: a refused request is not work (admin/includes/activity-hook.php)
    $home = rhUserHomePage($user_id, $role);
    if ($home !== null && $home !== $current_page) {
        // Their main page opens with a friendly card naming the page they tried
        // (admin/includes/access-notice.php), instead of a silent bounce.
        $page = strtolower(basename($current_page));
        $q = preg_match('/^[a-z0-9_-]{1,80}\.php$/', $page) ? '?no_access=' . rawurlencode($page) : '?no_access=page.php';
        if ($error === 'module_disabled') {
            $q .= '&why=module';
        }
        header('Location: ' . $home . $q);
        exit;
    }

    http_response_code(403);
    $username = (string)($_SESSION['admin_username'] ?? '');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>No Access</title></head>'
        . '<body style="font-family:system-ui,sans-serif;background:#f5f2eb;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;">'
        . '<div style="background:#fff;border:1px solid #d5cfc4;border-radius:6px;padding:36px 40px;max-width:420px;text-align:center;">'
        . '<div style="font-size:2rem;margin-bottom:10px;">&#128274;</div>'
        . '<h1 style="font-size:1.1rem;color:#3e3930;margin:0 0 10px;">Your account has no pages to open yet</h1>'
        . '<p style="font-size:.9rem;color:#7a6f63;line-height:1.6;margin:0 0 20px;">You are signed in as ' . htmlspecialchars($username) . ', but no part of the system has been switched on for your account yet. Nothing is wrong with your account. Ask your administrator to give you access, then sign in again.</p>'
        . '<a href="logout.php" style="display:inline-block;background:#7E684B;color:#fff;padding:10px 22px;border-radius:4px;text-decoration:none;font-size:.9rem;">Sign out</a>'
        . '</div></body></html>';
    exit;
}

/**
 * Output filter for the dashboards: every in-page link to an admin page the
 * signed-in user cannot open is removed. Button-like links (shortcuts, "manage",
 * "view all", quick-nav tiles) disappear; card and row links stay but go inert,
 * so no dashboard ever offers a door that bounces the user to "no access".
 * Super admins are never filtered; plain admins only when a super admin exists or limited them (rh_links_need_filter,
 * owner 2026-11-11). Only plain relative page links are touched.
 */
function rhStripDeniedLinks(string $html): string
{
    $uid = (int)($_SESSION['admin_user_id'] ?? 0);
    if (!rh_links_need_filter($uid, (string)($_SESSION['admin_role'] ?? ''))) { // owner 2026-11-11: plain admins too
        return $html;
    }
    $out = preg_replace_callback(
        '#<a\b([^>]*?)(?<![\w-])href="([a-z0-9][a-z0-9_-]*\.php)(?:[?\#][^"]*)?"([^>]*)>(.*?)</a>#is',
        function ($m) use ($uid) {
            if (in_array(strtolower($m[2]), ['logout.php', 'login.php', 'change-password.php', 'index.php', 'manifest.php'], true)
                || rhCanLinkTo($uid, strtolower($m[2]))) {
                return $m[0];
            }
            $attrs = $m[1] . $m[3];
            if (preg_match('#class="[^"]*(?:-btn|btn-|-link|qn-item|__action|ck-menu)[^"]*"#i', $attrs)) {
                return '';
            }
            return '<a' . $m[1] . 'aria-disabled="true" tabindex="-1" style="pointer-events:none;cursor:default"' . $m[3] . '>' . $m[4] . '</a>';
        },
        $html
    );
    return $out === null ? $html : $out;
}

/**
 * Server-side permission for a booking action, matching the buttons the UI
 * shows. Returns the permission key the action needs, or null when the action
 * is open to anyone who can open the booking screens (e.g. confirming a
 * pending booking, adding a note).
 *
 * $action  : checkin | cancel_checkin | checkout | noshow | cancel | payment | adjust_dates
 *            (or a booking status for status changes: checked-in, checked-out, cancelled, no-show)
 */
function rhBookingActionPermission(string $action, string $status = ''): ?string
{
    $key = $action === 'update_status' ? $status : $action;
    switch ($key) {
        case 'checkin': case 'checked-in': case 'cancel_checkin': case 'cancel-checkin':
            return 'checkin_guest';
        case 'checkout': case 'checked-out': case 'checkout_assess': case 'checkout_settle':
        // Owner 2026-11-13: adding / taking off nights on an in-house stay (and the date-based Extend stay) is front-desk
        // departure work; a refund leg additionally needs refund_payment (checked in includes/stay-nights.php).
        case 'extend_stay': case 'stay_nights_quote': case 'stay_nights_apply':
            return 'checkout_guest';
        case 'cancel': case 'cancelled': case 'noshow': case 'no-show':
            return 'cancel_booking';
        case 'payment': case 'update_payment': case 'consolidation_record':
            return 'payment_add';
        case 'reactivate': case 'reactivate_preview': case 'reactivate_apply':
            return 'reactivate_booking'; // an expired booking back to pending at today's rate (owner 2026-11-29)
        case 'preview_stay_correction': case 'stay_correction_apply':
            return 'correct_stay_after_checkout'; // a checked-out room's dates (group bookings plan A8, owner 2026-11-17)
        case 'adjust_dates': case 'admin_update_checkout_date':
        // Owner 2026-10-19: confirming/converting a booking and guest-bill (folio) charges need Edit Booking.
        case 'confirm': case 'confirmed': case 'convert': case 'convert_tentative':
        case 'add_charge': case 'add_menu_item': case 'void_charge':
        // Make a group / Make primary room / Remove from group (group bookings plan R3 / R5 / R6).
        case 'group_make_preview': case 'group_make_apply': case 'group_op_preview': case 'group_op_apply':
            return 'edit_booking';
    }
    return null;
}