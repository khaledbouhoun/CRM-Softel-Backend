<?php

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Imports the marketing catalogue that used to live in the website's own database (idempotent, matched on slug / internal name).
 * GestCom is the single commerce product: internal name "GestCom", website title "Commercial Solutions" (title_i18n).
 * Run once: php artisan db:seed --class=PublicProductsSeeder
 * Images: leave "image_path" empty to use the website's bundled picture, or upload/paste a URL in the CRM.
 */
class PublicProductsSeeder extends Seeder
{
    public function run(): void
    {
        $products = [
            [
                'slug' => 'gestcom',
                'name' => 'GestCom', // internal (CRM/Flutter) name; clients see the web title below
                'title' => [
                    'en' => 'Commercial Solutions',
                    'fr' => 'Solutions Commerciales',
                    'ar' => 'الحلول التجارية',
                ],
                'summary' => [
                    'en' => 'A complete commercial management solution designed to help businesses manage their day-to-day commercial operations efficiently.',
                    'fr' => 'Une solution complète de gestion commerciale conçue pour accompagner les entreprises dans la gestion efficace de leurs opérations quotidiennes.',
                    'ar' => 'حل متكامل للتسيير التجاري يساعد المؤسسات على إدارة عملياتها التجارية اليومية بكفاءة.',
                ],
                'description' => [
                    'en' => 'GESTCOM provides the essential tools needed to manage commercial activities, including purchasing, sales, invoicing, customers, suppliers, stock management and financial follow-up. Designed around real business workflows, it provides a centralized environment for managing day-to-day commercial operations.',
                    'fr' => 'GESTCOM regroupe les outils essentiels nécessaires à la gestion des activités commerciales, notamment les achats, les ventes, la facturation, les clients, les fournisseurs, les stocks et le suivi financier. Conçu autour des réalités de l’entreprise, il offre un environnement centralisé pour gérer efficacement les opérations quotidiennes.',
                    'ar' => 'يوفر جيستكوم الأدوات الأساسية اللازمة لإدارة النشاط التجاري، بما في ذلك المشتريات والمبيعات والفوترة والعملاء والموردين وتسيير المخزون والمتابعة المالية. وقد صُمم وفق احتياجات العمل اليومية لتوفير بيئة موحدة لإدارة العمليات التجارية بكفاءة.',
                ],
                'tech_stack' => [
                    'en' => [
                        'Purchasing',
                        'Sales',
                        'Inventory',
                        'Treasury',
                    ],
                    'fr' => [
                        'Achats',
                        'Ventes',
                        'Gestion des stocks',
                        'Trésorerie',
                    ],
                    'ar' => [
                        'المشتريات',
                        'المبيعات',
                        'إدارة المخزون',
                        'الخزينة',
                    ],
                ],
                'sort_order' => 1,
            ],
        ];

        foreach ($products as $d) {
            // Match on slug OR internal name so an existing row (e.g. created by GestComConfiguratorSeeder)
            // is updated instead of triggering a products_name_unique duplicate.
            $name = $d['name'] ?? $d['title']['en'];
            $product = Product::query()->where('slug', $d['slug'])->orWhere('name', $name)->first() ?? new Product;

            $product->forceFill([
                'slug' => $d['slug'],
                'name' => $name,
                'title_i18n' => $d['title'],
                'summary_i18n' => $d['summary'],
                'description_i18n' => $d['description'],
                'tech_stack_i18n' => $d['tech_stack'],
                'description' => $d['summary']['en'],
                'sort_order' => $d['sort_order'],
                'is_active' => true,
                'is_active_on_web' => true,
            ])->save();
        }
    }
}
