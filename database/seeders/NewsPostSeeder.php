<?php

namespace Database\Seeders;

use App\Models\NewsPost;
use Illuminate\Database\Seeder;

/**
 * Fictitious website news / announcements covering every use of the module: maintenance notice, milestone,
 * survey link, promo, pinned alert, plus a draft and a scheduled post (both hidden from the public feed).
 *
 * Idempotent (keyed by slug): safe to run again with
 *   php artisan db:seed --class=NewsPostSeeder
 * Posts have no images; add one from the desktop app to see the image layout.
 */
class NewsPostSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->posts() as $post) {
            NewsPost::query()->updateOrCreate(['slug' => $post['slug']], $post + ['created_by' => 'Seeder']);
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function posts(): array
    {
        return [
            // Pinned maintenance notice with a time range.
            [
                'slug' => 'maintenance-programmee-du-serveur',
                'title' => 'صيانة مجدولة للخادم',
                'content' => "سيتم إجراء **صيانة دورية** للخادم لتحسين الأداء وتحديث أنظمة الأمان.\n\n- قد تتوقف خدمة الموقع وبوابة العملاء مؤقتًا.\n- لن تتأثر بياناتكم بأي شكل.\n\nنعتذر عن أي إزعاج ونشكركم على تفهمكم.",
                'badge_text' => 'تنبيه هام',
                'badge_color' => 'warning',
                'event_time' => 'اليوم من 16:00 إلى 17:00',
                'is_pinned' => true,
                'is_published' => true,
                'published_at' => now()->subHours(2),
            ],
            // Milestone.
            [
                'slug' => 'plus-de-100-clients-en-2026',
                'title' => 'أكثر من 100 عميل وثقوا بنا هذا العام',
                'content' => "تجاوز عدد عملائنا **100 عميل** خلال هذه السنة، من تجار الجملة والتجزئة إلى المؤسسات الصناعية.\n\nشكرًا لكل من وضع ثقته في حلولنا، ونَعِدكم بمواصلة التطوير والدعم.",
                'badge_text' => 'إنجاز',
                'badge_color' => 'success',
                'is_published' => true,
                'published_at' => now()->subDays(3),
            ],
            // Survey through an external form.
            [
                'slug' => 'enquete-de-satisfaction-clients',
                'title' => 'شاركونا رأيكم في خدماتنا',
                'content' => 'ساعدونا على التحسّن: استبيان قصير لا يستغرق أكثر من **دقيقتين** حول جودة الدعم والبرامج.',
                'badge_text' => 'استبيان',
                'badge_color' => 'info',
                'action_url' => 'https://forms.gle/example-softel-survey',
                'action_button_text' => 'املأ الاستبيان',
                'is_published' => true,
                'published_at' => now()->subDays(5),
            ],
            // Product update, French.
            [
                'slug' => 'nouvelle-version-de-la-gestion-commerciale',
                'title' => 'Nouvelle version de la gestion commerciale',
                'content' => "La version **4.2** est disponible :\n\n- Facturation plus rapide\n- Nouveaux états de stock\n- Corrections de stabilité\n\nLa mise à jour est gratuite pour les clients sous contrat de maintenance.",
                'badge_text' => 'Mise à jour',
                'badge_color' => 'primary',
                'action_url' => 'https://example.com/changelog',
                'action_button_text' => 'Voir les nouveautés',
                'is_published' => true,
                'published_at' => now()->subDays(8),
            ],
            // Promo with a custom hex colour.
            [
                'slug' => 'offre-de-fin-d-annee-formation-gratuite',
                'title' => 'Offre de fin d’année : formation offerte',
                'content' => "Pour toute nouvelle licence souscrite avant la fin de l'année, une **session de formation** est offerte à votre équipe.",
                'badge_text' => 'Offre',
                'badge_color' => '#D97706',
                'event_time' => 'Jusqu’au 31 décembre',
                'action_url' => 'https://example.com/contact',
                'action_button_text' => 'Profiter de l’offre',
                'is_published' => true,
                'published_at' => now()->subDays(10),
            ],
            // Plain announcement, English, no badge.
            [
                'slug' => 'new-support-hours',
                'title' => 'New support hours',
                'content' => 'Our support team is now available Sunday to Thursday, **08:30 to 17:00**. Urgent requests can still be opened any time from your customer area.',
                'is_published' => true,
                'published_at' => now()->subDays(14),
            ],
            // Draft: visible in the desktop app only.
            [
                'slug' => 'brouillon-lancement-nouveau-module',
                'title' => 'إطلاق وحدة جديدة قريبًا',
                'content' => 'مسودة: نعمل على وحدة جديدة وسنعلن عن التفاصيل قريبًا.',
                'badge_text' => 'قريبًا',
                'badge_color' => 'neutral',
                'is_published' => false,
                'published_at' => null,
            ],
            // Scheduled: published, but only goes live on its date.
            [
                'slug' => 'journee-portes-ouvertes',
                'title' => 'يوم مفتوح لعملائنا',
                'content' => 'ندعوكم إلى **يوم مفتوح** لاكتشاف جديد حلولنا والتحدث مع فريقنا مباشرة.',
                'badge_text' => 'فعالية',
                'badge_color' => 'primary',
                'event_time' => 'السبت القادم من 10:00 إلى 14:00',
                'is_published' => true,
                'published_at' => now()->addDays(4),
            ],
        ];
    }
}
