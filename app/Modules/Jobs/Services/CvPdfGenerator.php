<?php

namespace App\Modules\Jobs\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Jobs\Models\SeekerProfile;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Generates a PDF CV from a job seeker's profile (JOB02, DEC18, I18N07).
 *
 * Never includes phone numbers or email addresses: employers contact applicants
 * exclusively through WHY ME's in-app messaging. Uses DejaVu Sans so Igbo
 * characters and tone marks (ị ọ ụ ṅ) render cleanly.
 */
class CvPdfGenerator
{
    private const HEADINGS = [
        'en' => [
            'summary' => 'Professional Summary',
            'skills' => 'Skills',
            'experience' => 'Work Experience',
            'education' => 'Education & Training',
            'contact_note' => 'Contact this candidate through WHY ME in-app messaging.',
        ],
        'ig' => [
            'summary' => 'Nkọwa Nkenke',
            'skills' => 'Nkà na Ikike',
            'experience' => 'Ahụmahụ Ọrụ',
            'education' => 'Agụmakwụkwọ na Ọzụzụ',
            'contact_note' => 'Kpọtụrụ onye a site na ozi ime ngwa WHY ME.',
        ],
    ];

    public function render(User $user, SeekerProfile $profile, string $locale = 'en'): string
    {
        $labels = self::HEADINGS[$locale] ?? self::HEADINGS['en'];
        $profile->loadMissing('location');

        $name = e($user->name ?: $user->publicName());
        $headline = e((string) ($profile->headline ?? ''));
        $location = e((string) ($profile->location?->name ?? ''));
        $bio = nl2br(e((string) ($profile->bio ?? '')));

        $skillsHtml = '';
        if (! empty($profile->skills)) {
            $pills = array_map(
                fn ($skill) => '<span class="pill">'.e((string) $skill).'</span>',
                $profile->skills,
            );
            $skillsHtml = '<div class="section"><h2>'.e($labels['skills']).'</h2><div class="pills">'.implode(' ', $pills).'</div></div>';
        }

        $experienceHtml = '';
        if (! empty($profile->experience)) {
            $items = [];
            foreach ($profile->experience as $exp) {
                if (! is_array($exp)) {
                    continue;
                }
                $role = e((string) ($exp['role'] ?? ''));
                $company = e((string) ($exp['company'] ?? ''));
                $period = e((string) ($exp['period'] ?? ''));
                $summary = ! empty($exp['summary']) ? '<p class="item-body">'.nl2br(e((string) $exp['summary'])).'</p>' : '';
                $items[] = "<div class=\"item\"><div class=\"item-head\"><strong>{$role}</strong> — {$company} <span class=\"muted\">({$period})</span></div>{$summary}</div>";
            }
            if ($items !== []) {
                $experienceHtml = '<div class="section"><h2>'.e($labels['experience']).'</h2>'.implode('', $items).'</div>';
            }
        }

        $educationHtml = '';
        if (! empty($profile->education)) {
            $items = [];
            foreach ($profile->education as $edu) {
                if (! is_array($edu)) {
                    continue;
                }
                $qual = e((string) ($edu['qualification'] ?? ''));
                $inst = e((string) ($edu['institution'] ?? ''));
                $year = e((string) ($edu['year'] ?? ''));
                $items[] = "<div class=\"item\"><div class=\"item-head\"><strong>{$qual}</strong> — {$inst} <span class=\"muted\">({$year})</span></div></div>";
            }
            if ($items !== []) {
                $educationHtml = '<div class="section"><h2>'.e($labels['education']).'</h2>'.implode('', $items).'</div>';
            }
        }

        $summaryHtml = filled($profile->bio)
            ? '<div class="section"><h2>'.e($labels['summary']).'</h2><p>'.$bio.'</p></div>'
            : '';

        $metaParts = array_filter([$headline, $location]);
        $metaHtml = $metaParts !== [] ? '<p class="subtitle">'.implode(' · ', $metaParts).'</p>' : '';

        $html = <<<HTML
<!DOCTYPE html>
<html lang="{$locale}">
<head>
    <meta charset="utf-8">
    <title>{$name} — CV</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 11pt;
            line-height: 1.5;
            color: #1A241E;
            margin: 28px;
        }
        .header {
            border-bottom: 2px solid #027F45;
            padding-bottom: 12px;
            margin-bottom: 18px;
        }
        h1 {
            font-size: 20pt;
            margin: 0;
            color: #027F45;
        }
        .subtitle {
            font-size: 11pt;
            color: #4A5A50;
            margin: 4px 0 0 0;
        }
        .contact-note {
            font-size: 9pt;
            color: #4A5A50;
            margin: 6px 0 0 0;
        }
        .section {
            margin-bottom: 16px;
        }
        h2 {
            font-size: 12pt;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #027F45;
            border-bottom: 1px solid #D6E0DA;
            padding-bottom: 4px;
            margin: 0 0 8px 0;
        }
        .pills {
            margin-top: 4px;
        }
        .pill {
            display: inline-block;
            background: #EAF5EF;
            color: #025E33;
            padding: 3px 8px;
            border-radius: 4px;
            font-size: 9.5pt;
            margin: 0 6px 6px 0;
        }
        .item {
            margin-bottom: 10px;
        }
        .item-head {
            font-size: 10.5pt;
        }
        .item-body {
            margin: 3px 0 0 0;
            font-size: 10pt;
            color: #2F3E35;
        }
        .muted {
            color: #5A6B60;
            font-size: 9.5pt;
        }
    </style>
</head>
<body>
    <div class="header">
        <h1>{$name}</h1>
        {$metaHtml}
        <p class="contact-note">{$labels['contact_note']}</p>
    </div>
    {$summaryHtml}
    {$skillsHtml}
    {$experienceHtml}
    {$educationHtml}
</body>
</html>
HTML;

        return Pdf::loadHTML($html)->setPaper('a4')->output();
    }
}
