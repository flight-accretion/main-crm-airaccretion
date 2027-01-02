<?php

/**
 * Sales WhatsApp AI service families (ProductServiceFamilyService).
 *
 * - The nine existing families keep the router's built-in phrases
 *   (WhatsAppDeterministicRouterService); "phrases" here only ADD synonyms
 *   (misspellings only; phrases that would decide a pending product mapping,
 *   such as "plane tour" or "do dham", are added after owner confirmation).
 * - New families are registered but DISABLED until the owner confirms the
 *   product mappings and behaviour (docs/whatsapp-ai-product-family-approval-2026-12-27.md).
 *   A disabled family is never returned by routing, and a product stored with
 *   a disabled family falls back to its name rule.
 * - type: standalone (discoverable on its own) or addon (only alongside a
 *   booking; never offered as a trip by itself).
 * - medical_urgent: urgent wording hands over immediately (P1).
 * - custom_quote: pricing needs a human quotation; the AI never quotes.
 * - requirements: what the AI collects for this family, in order (used by the
 *   Admin Agent Prompt and the mapping report); never force other fields.
 * - check_first: phrases checked before the built-in rules (for medical
 *   transport whose wording overlaps "patient transfer").
 */

$flag = fn (string $name) => filter_var(env($name, false), FILTER_VALIDATE_BOOLEAN);

return [
    'families' => [
        'air_ambulance' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => true, 'custom_quote' => true,
            'requirements' => ['route', 'date', 'patient_condition'],
            'phrases' => [],
        ],
        'yacht' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['city', 'date', 'guests', 'occasion', 'time', 'budget'],
            'phrases' => ['yatch'],
        ],
        'speed_boat' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['city', 'date', 'guests'],
            'phrases' => [],
        ],
        'hot_air_balloon' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['city', 'date', 'guests'],
            'phrases' => ['hot air baloon'],
        ],
        'pilgrimage' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['route', 'date', 'guests'],
            'phrases' => [],
        ],
        'private_aircraft_charter' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => true,
            'requirements' => ['route', 'date', 'guests'],
            'phrases' => ['chartered plane'],
        ],
        'private_helicopter_charter' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => true,
            'requirements' => ['route', 'date', 'guests'],
            'phrases' => ['helicopter on rent'],
        ],
        'plane_joyride' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['city', 'date', 'guests', 'occasion'],
            'phrases' => [],
        ],
        'helicopter_joyride' => [
            'enabled' => true, 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['city', 'date', 'guests', 'occasion'],
            'phrases' => ['heli joyride', 'helicopter joy ride', 'chopper ride'],
        ],

        // ---- Registered, awaiting owner confirmation (disabled) ----
        'helicopter_transfer' => [
            'enabled' => $flag('WHATSAPP_AI_FAMILY_HELICOPTER_TRANSFER_ENABLED'), 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => false,
            'requirements' => ['route', 'date', 'guests', 'luggage'],
            'phrases' => ['helicopter transfer', 'heli transfer', 'helicopter shuttle', 'gangtok helicopter', 'bagdogra helicopter', 'helicopter from bagdogra', 'helicopter to gangtok'],
        ],
        'flower_shower' => [
            'enabled' => $flag('WHATSAPP_AI_FAMILY_FLOWER_SHOWER_ENABLED'), 'type' => 'standalone', 'medical_urgent' => false, 'custom_quote' => true,
            'requirements' => ['city', 'date', 'occasion', 'venue'],
            'phrases' => ['flower shower', 'flower drop', 'petal shower', 'pushp varsha', 'phool barsana', 'phool ki barish', 'पुष्प वर्षा', 'फूलों की बारिश'],
        ],
        'ground_ambulance' => [
            'enabled' => $flag('WHATSAPP_AI_FAMILY_GROUND_AMBULANCE_ENABLED'), 'type' => 'standalone', 'medical_urgent' => true, 'custom_quote' => true, 'check_first' => true,
            'requirements' => ['route', 'date', 'patient_condition'],
            'phrases' => ['ground ambulance', 'road ambulance', 'ambulance by road', 'ambulance van', 'सड़क एम्बुलेंस'],
        ],
        'train_ambulance' => [
            'enabled' => $flag('WHATSAPP_AI_FAMILY_TRAIN_AMBULANCE_ENABLED'), 'type' => 'standalone', 'medical_urgent' => true, 'custom_quote' => true, 'check_first' => true,
            'requirements' => ['route', 'date', 'patient_condition'],
            'phrases' => ['train ambulance', 'rail ambulance', 'ambulance by train', 'patient by train', 'ट्रेन एम्बुलेंस'],
        ],
        'cab_addon' => [
            'enabled' => $flag('WHATSAPP_AI_FAMILY_ADDONS_ENABLED'), 'type' => 'addon', 'medical_urgent' => false, 'custom_quote' => true,
            'requirements' => ['pickup_location', 'time'],
            'phrases' => ['cab service', 'pickup and drop', 'pick up and drop', 'airport pickup'],
        ],
        'hotel_addon' => [
            'enabled' => $flag('WHATSAPP_AI_FAMILY_ADDONS_ENABLED'), 'type' => 'addon', 'medical_urgent' => false, 'custom_quote' => true,
            'requirements' => ['city', 'date', 'guests'],
            'phrases' => ['hotel booking', 'hotel stay', 'accommodation'],
        ],
    ],
];
