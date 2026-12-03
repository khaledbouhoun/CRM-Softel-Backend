<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InterventionType extends Model
{
    protected $guarded = [];

    /** Retired types: kept (inactive) because existing interventions reference them. */
    public const LEGACY_CODES = ['question', 'remark', 'fix', 'service'];

    /** Official team workflow: code, name, source, color, definition ("Contenu d'intervention"). */
    public const DEFAULTS = [
        ['bug', 'Bug', 'both', '#DC2626', 'Erreurs logicielles (Calcul, Message, Affichage, ...)'],
        ['remarque_developpee', 'Remarque à développer', 'both', '#8B5CF6', 'Les remarques clients'],
        ['mise_a_jour_data', 'Mise à jour Data', 'employee', '#0EA5E9', 'Mise à jour de la base de données via script de mise à jour (Script MAJ)'],
        ['mise_a_jour_exe', 'Mise à jour Exe', 'employee', '#16A34A', 'Mise à jour des exécutables pour correction de bug ou remarque'],
        ['assistance_technique', 'Assistance technique', 'both', '#009EE0', 'Expliquer des informations techniques (EMS, Cobian, Réseau, etc.) au client'],
        ['suivi_technique_interne', 'Suivi technique Interne', 'employee', '#64748B', "Interventions techniques liées au logiciel effectuées par l'équipe (Archivage, EMS, Script pour corriger une erreur, ...)"],
        ['suivi_technique_externe', 'Suivi technique Externe', 'employee', '#94A3B8', 'Problèmes techniques externes hors responsabilité directe (Réseau, Imprimante, Problème Windows, ...)'],
        ['reinstallation_poste', 'Réinstallation de poste', 'employee', '#F97316', 'Réinstallation du poste (même PC ou autre) avec reconfiguration des paramètres BD système'],
        ['reinstallation_serveur', 'Réinstallation de serveur', 'employee', '#EA580C', 'Réinstallation de la licence / serveur (même PC ou autre)'],
        ['backup_restore', 'Backup & Restore', 'employee', '#B91C1C', 'Éliminer les erreurs depuis la base de données (sauvegarde / restauration)'],
        ['acces_distance', 'Accès à distance', 'both', '#0891B2', 'Configuration DNS, modem et accès à distance'],
        ['suivi_metier', 'Suivi métier', 'both', '#7C3AED', 'Expliquer plusieurs options (Mise à jour) ou gestion (Multi-dépôt, Multi-journaux, ...) / Accompagner les nouveaux clients'],
        ['suivi_metier_technique', 'Suivi métier_technique', 'employee', '#6D28D9', "Intervention directe dans le fonctionnement du logiciel sans explication au client (Recalcul, Importation des données, Modification d'un paramètre, ...)"],
        ['application_mobile', 'Application mobile', 'both', '#059669', "Installation, configuration et suivi de l'application mobile"],
        ['accompagnement', 'Accompagnement', 'employee', '#F59E0B', 'Expliquer ponctuellement une option ou fonctionnalité du logiciel'],
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
