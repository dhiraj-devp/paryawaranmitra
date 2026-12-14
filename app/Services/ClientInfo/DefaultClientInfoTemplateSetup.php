<?php

namespace App\Services\ClientInfo;

use App\Actions\ClientInfo\SaveClientInfoTemplate;
use App\Enums\Portal;
use App\Enums\RecordStatus;
use App\Models\ClientInfoTemplate;
use App\Models\Service;
use App\Models\User;

class DefaultClientInfoTemplateSetup
{
    public const REFERENCE_TEMPLATE_CODE = 'MPCB-CTE-CI-CASTING-MIDC';

    public function __construct(private SaveClientInfoTemplate $saveTemplate) {}

    /**
     * Safely ensure the reference CI Casting C-to-E template exists once without duplicating templates or revisions.
     */
    public function ensureReferenceTemplates(?User $actor = null): ?ClientInfoTemplate
    {
        $existing = ClientInfoTemplate::query()
            ->where('code', self::REFERENCE_TEMPLATE_CODE)
            ->first();

        if ($existing !== null && $existing->current_revision_id !== null) {
            return $existing;
        }

        $service = Service::query()->where('code', 'CTE')->first();
        if ($service === null) {
            return null;
        }

        $resolvedActor = $actor ?? User::query()->where('is_active', true)->orderBy('id')->first();

        $feeBands = [
            [
                'band_type' => 'investment_slab',
                'label' => '10 Up to - 60 Lac (Under)',
                'min_investment_lakhs' => '0.00',
                'min_inclusive' => true,
                'max_investment_lakhs' => '60.00',
                'max_inclusive' => true,
                'term_label' => '1 Terms for 5 Yrs',
                'amount' => '1500.00',
            ],
            [
                'band_type' => 'investment_slab',
                'label' => '60 Up to - 1 Cr (Under)',
                'min_investment_lakhs' => '60.00',
                'min_inclusive' => false,
                'max_investment_lakhs' => '100.00',
                'max_inclusive' => true,
                'term_label' => '1 Terms for 5 Yrs',
                'amount' => '5000.00',
            ],
            [
                'band_type' => 'investment_slab',
                'label' => '1 Up to - 5 Cr (Under)',
                'min_investment_lakhs' => '100.00',
                'min_inclusive' => false,
                'max_investment_lakhs' => '500.00',
                'max_inclusive' => true,
                'term_label' => '1 Terms for 5 Yrs',
                'amount' => '15000.00',
            ],
            [
                'band_type' => 'investment_slab',
                'label' => '5 Up to - 10 Cr (Under)',
                'min_investment_lakhs' => '500.00',
                'min_inclusive' => false,
                'max_investment_lakhs' => '1000.00',
                'max_inclusive' => true,
                'term_label' => '1 Terms for 5 Yrs',
                'amount' => '25000.00',
            ],
            [
                'band_type' => 'process_fee',
                'label' => 'C TO E APPLICATION PROCESS FEE',
                'term_label' => null,
                'amount' => '5000.00',
            ],
        ];

        $sections = [
            [
                'section_key' => 'annexure_a_documents',
                'annexure_label' => 'Annexure - A',
                'section_type' => 'documents',
                'heading' => '*MPCB INDUSTRY DOCUMENT LIST*',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 1,
                'content_json' => [
                    'document_items' => [
                        [
                            'title' => 'CA Certificate (Format Attached)',
                            'note' => '(Note: In the CA Certificate, the costs of Land, Building, Plant & Machinery, and Furniture & Fixtures should not be shown together; they must be shown separately.)',
                        ],
                        ['title' => 'Udyam Aadhar Certificate', 'note' => null],
                        ['title' => 'Incorporation / LLP (If Applicable)', 'note' => null],
                        ['title' => 'Production Process Flow Chart', 'note' => null],
                        ['title' => 'Industries Letter Head 1 & Rubber Stamp', 'note' => null],
                        ['title' => 'MIDC Plot Possession Receipt', 'note' => null],
                        ['title' => 'MIDC Sub Leased Agreement Copy.', 'note' => null],
                        ['title' => 'Location GPS Camera Photos on Mobile Phone.', 'note' => null],
                        ['title' => 'Firm PAN Card (If Applicable)', 'note' => null],
                        ['title' => 'List Of Director / Partner (If Applicable)', 'note' => null],
                        ['title' => 'Authorized Person Aadhar Card & PAN Card', 'note' => null],
                        ['title' => 'Layout Plan & Building Plan.', 'note' => null],
                        ['title' => 'Email ID & Mobile Number for Registration.', 'note' => null],
                        ['title' => 'List Of Raw Material (Monthly Data Approx)', 'note' => null],
                        ['title' => 'List Of Finished Products (Monthly Data Approx)', 'note' => null],
                    ],
                    'paragraphs' => [],
                    'bullets' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_c_govt_fee_notes',
                'annexure_label' => 'Annexure - C',
                'section_type' => 'notes_list',
                'heading' => 'Govt. FEE & Penal Charges RELATED NOTE –',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 2,
                'content_json' => [
                    'bullets' => [
                        'The above-mentioned fee will be applicable based on the total investment in your business as shown in the CA Certificate.',
                        'If construction has been carried out or is ongoing without obtaining permission from the M.P.C.B. Department, a penalty from the office will be applicable.',
                        'Additionally, for some cases where the land is on a rental basis and the shed is already constructed, or if a plot is purchased and the previous owner has already carried out construction, and you only bring in machinery and carry out installation, the office penalty will still be applicable.',
                        'Any other additional fees levied by the office will also need to be paid.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_intro',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'INFORMATION',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 3,
                'content_json' => [
                    'paragraphs' => [
                        'Kindly read / print and verify all the details for your reference, so that no inconvenience arises during the process and complete transparency and trust can be maintained in your work. If you have any difficulty or doubt regarding this matter, please contact us on the above-mentioned number. Thank you.',
                    ],
                    'bullets' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_application',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'APPLICATION',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 4,
                'content_json' => [
                    'bullets' => [
                        'After applying for the C to E (Consent to Establish) certificate, you will receive an Acknowledgment copy for further proceedings. This acknowledgment should be submitted wherever your further process is pending, such as in any Government office or Bank, if required.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_office_fee',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'OFFICE FEE RELATED (DEPT. FEE RELATED)',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 5,
                'content_json' => [
                    'bullets' => [
                        'As per the department rules, the land for obtaining a C to E (Consent to Establish) certificate must be vacant and free from any type of construction. If any construction is found on the land, a penalty may be applicable.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_office_letters',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'OFFICE LETTERS AND REPLIES (OFFICE LETTER AND REPLY RELATED)',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 6,
                'content_json' => [
                    'bullets' => [
                        'If you receive any E-Mail or Mobile Text Message from the Maharashtra Pollution Control Board (MPCB) office, you should immediately contact us so that we can check your submitted file. Accordingly, office-related communications such as Scrutiny Letter, Warning Notice for Refusal, Refusal Order, Show Cause Notice, Closure Direction, Proposed Direction, Restart Order, or any other office letters can be shared with you for your information. Based on these letters, further replies and submission of required documents will continue.',
                    ],
                    'paragraphs' => [
                        '(It is necessary to take a screenshot of the received Text Message or E-Mail and send it to us on this WhatsApp number.)',
                    ],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_pending_docs',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'REGARDING SUBMISSION OF PENDING DOCUMENTS',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 7,
                'content_json' => [
                    'bullets' => [
                        'After submission of the file in the office, if the department requests any documents through the above-mentioned letters or if any documents from your side are incomplete/pending, the same should be submitted within the prescribed time limit; otherwise, there is a possibility that the file may be rejected.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_pollution_control',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'INSTALLATION OF POLLUTION CONTROL SYSTEMS AS PER DEPARTMENT RULES (APCS & WPCS RELATED)',
                'subheading' => null,
                'is_optional' => true,
                'is_visible' => true,
                'display_order' => 8,
                'content_json' => [
                    'bullets' => [
                        'APCS – As per MPCB rules, your industry must install properly ENCLOSED FURNACES, CHIMNEY, DUST COLLECTOR, SCRUBBER, CYCLONE and any other applicable systems required to control air pollution.',
                        'WPCS – As per MPCB rules, if hazardous water, chemicals, or wastewater is generated during production in your industry, then systems such as ETP, STP, ZLD, RO, DM, LTP, or any other applicable treatment systems must be installed to prevent water pollution.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_follow_up',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'FILE FOLLOW-UP (FILE FOLLOW-UP RELATED)',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 9,
                'content_json' => [
                    'bullets' => [
                        'Sometimes, due to technical issues, the notices/messages mentioned above may not be delivered to you through E-Mail or Text Message. Therefore, regular follow-up of the file is necessary.',
                        'Even if you do not receive any message or email, you or your industry representative are requested to take follow-up regarding the current status of your application by sending reminder messages or making calls to us.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
            [
                'section_key' => 'annexure_d_rejection',
                'annexure_label' => 'Annexure - D',
                'section_type' => 'info_block',
                'heading' => 'FILE REJECTION & FEE RELATED (REJECTION & FEE RELATED)',
                'subheading' => null,
                'is_optional' => false,
                'is_visible' => true,
                'display_order' => 10,
                'content_json' => [
                    'bullets' => [
                        'If proper follow-up is not maintained regarding this matter, your file may get rejected, and you may have to submit a fresh application to the department.',
                        'Also, once the file is rejected, while applying again for a new C to E application, you will have to pay the fees again. The fee paid for the previous C to E application cannot be adjusted or carried forward in the new application.',
                    ],
                    'paragraphs' => [],
                    'numbered_points' => [],
                ],
            ],
        ];

        return $this->saveTemplate->execute(
            attributes: [
                'code' => self::REFERENCE_TEMPLATE_CODE,
                'name' => 'MPCB Consent to Establish — CI Casting (MIDC Plot)',
                'service_id' => $service->id,
                'application_type' => 'C to E',
                'project_activity' => 'CI Casting',
                'industry_category' => null,
                'location_type' => 'MIDC Plot',
                'status' => RecordStatus::Active,
                'is_default' => true,
                'header_subtitle' => '(PROJECT ACTIVITY – CI CASTING) (Application – C to E) (LOCATION – MIDC PLOT)',
                'document_list_title' => '*MPCB INDUSTRY DOCUMENT LIST*',
                'document_list_note' => '(Note – Apart from the above-mentioned documents, if any additional documents are required, they will be communicated. Similarly, if the office requests any specific documents, they will need to be submitted accordingly. For technical information, we will make the necessary contact.)',
                'fee_structure_title' => 'MPCB INDUSTRIES FEE STRUCTURE',
                'fee_structure_subtitle' => '*( CONSENT TO ESTABLISH)* (1 TERMS FOR 5 YRS)',
                'fee_structure_note' => 'Note - Scrutiny Letter, Warning Notice, Show Cause Notice, Refusal Notice and any Other file related reply, Annual Return, Bank Guarantee Online Submission, Environment Statement & Any other application consulting fee applicable (Fee is depend on work).',
                'change_notes' => 'Initial setup from MPCB C to E - CI Casting reference document (configurable values).',
            ],
            feeBands: $feeBands,
            sections: $sections,
            actor: $resolvedActor,
        );
    }
}
