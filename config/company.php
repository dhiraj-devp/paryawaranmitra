<?php

return [

    'legal_name' => env('COMPANY_LEGAL_NAME', 'Paryavaran Mitra'),

    'address' => env('COMPANY_ADDRESS'),

    'phone' => env('COMPANY_PHONE'),

    'email' => env('COMPANY_EMAIL'),

    /*
    | A GSTIN is printed only when the office sets one here.
    | The application does not supply a sample tax number.
    */
    'gstin' => env('COMPANY_GSTIN'),

    /*
    | Structured header details used by Client Information PDFs.
    | Kept here as the single source of truth without hardcoding in views.
    */
    'client_info' => [
        'brand_title' => env('COMPANY_PDF_BRAND_TITLE', 'PARYAVARN MITRA'),
        'water_utility_title' => env('COMPANY_WATER_UTILITY_TITLE', 'WATER UTILITY SERVICES'),
        'water_utility_services' => env(
            'COMPANY_WATER_UTILITY_SERVICES',
            'ETP, STP, LTP, RO, DM PLANT, SOFTENER - Execution, Installation, Commissioning, R&M & Service Provider.'
        ),
        'mpcb_consulting_title' => env('COMPANY_MPCB_CONSULTING_TITLE', 'MPCB LEGAL CONSULTING'),
        'mpcb_legal_consulting' => env(
            'COMPANY_MPCB_LEGAL_CONSULTING',
            'Industrial, Hospital, Workshop, Hotel, Motel, Apartments, IT Parks, - Establish, Operate, Renewal, Expansion, Amalgamation, Supporting Environment Statement, Hazardous Report & All Type of Annual Return.'
        ),
        'registered_address' => env(
            'COMPANY_PDF_ADDRESS',
            env('COMPANY_ADDRESS') ?: 'Office No.24, Savitribai Phule Vyapari Sankul, Near Ahilyanagar MPCB Office, Opp. Nagar Tahasil Office, Savedi, Ahilyanagar, Maharashtra, India, Pincode – 414003.'
        ),
        'whatsapp_mobile' => env('COMPANY_WHATSAPP_MOBILE', env('COMPANY_PHONE') ?: '7447271744'),
        'support_email' => env('COMPANY_SUPPORT_EMAIL', env('COMPANY_EMAIL') ?: 'paryavarnmitrahelp@gmail.com'),
        'emergency_title' => env('COMPANY_EMERGENCY_TITLE', '* - EMERGENCY AND MORE INFORMATION - *'),
        'emergency_contact' => env('COMPANY_EMERGENCY_CONTACT', 'Mr. Prasad C. Saindane Sir – +91 84464 96415'),
    ],
];
