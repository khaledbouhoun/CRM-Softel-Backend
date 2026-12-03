<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Reusable consultation topic attached to interventions (counted in support analytics). */
class InterventionDetail extends Model
{
    /** Initial catalog, derived from the team's "Contenu d'intervention" examples. */
    public const DEFAULTS = [
        'Erreur calcul', 'Erreur message', 'Erreur affichage', 'Script MAJ BD', 'EMS', 'Cobian',
        'Problème réseau', 'Problème imprimante', 'Problème Windows', 'Archivage', 'Recalcul',
        'Importation des données', 'Modification paramètre', 'Configuration DNS / Modem',
        'Multi-dépôt / Multi-journaux', 'Installation / Config Mobile',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'intervention_type_id' => 'integer', 'sort_order' => 'integer'];
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(InterventionType::class, 'intervention_type_id');
    }

    public function interventions(): BelongsToMany
    {
        return $this->belongsToMany(Intervention::class, 'intervention_intervention_detail');
    }
}
