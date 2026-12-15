<?php
// get_impayes_stats.php - Fonction réutilisable pour compter les élèves non à jour
// Utilisable sur n'importe quelle page : dashboard, accueil, etc.

if (!function_exists('getImpayesStats')) {
    /**
     * Retourne les statistiques des élèves non à jour
     * @return array{
     *   total: int,
     *   impayes: int,
     *   non_inscrits: int,
     *   montant_impaye: float
     * }
     */
    function getImpayesStats(PDO $pdo): array {
        $stats = [
            'total' => 0,
            'impayes' => 0,
            'non_inscrits' => 0,
            'montant_impaye' => 0.0
        ];

        try {
            // Détecter la clé primaire eleves
            $stmt = $pdo->query("SHOW COLUMNS FROM eleves LIKE 'id_eleve'");
            $primary_key = $stmt->rowCount() > 0 ? 'id_eleve' : 'id';

            // Détecter la FK eleve dans inscriptions
            $fk_eleve = 'id_eleve';
            $stmt = $pdo->query("SHOW COLUMNS FROM inscriptions LIKE 'id_t_eleve'");
            if ($stmt->rowCount() > 0) {
                $fk_eleve = 'id_t_eleve';
            }

            // Comptage des impayés
            $sql = "
                SELECT 
                    CASE 
                        WHEN COUNT(i.id_inscription) = 0 THEN 'non_inscrit'
                        WHEN (COALESCE(SUM(i.montant_net), 0) - COALESCE(SUM(p.montant_paye), 0)) > 0 THEN 'impaye'
                        ELSE 'a_jour'
                    END as statut_global,
                    (COALESCE(SUM(i.montant_net), 0) - COALESCE(SUM(p.montant_paye), 0)) as reste
                FROM eleves e
                LEFT JOIN inscriptions i ON i.$fk_eleve = e.$primary_key AND i.statut != 'annule'
                LEFT JOIN paiements p ON p.id_eleve = e.$primary_key AND p.statut = 'valide'
                WHERE e.statut = 'ACTIF'
                GROUP BY e.$primary_key
                HAVING statut_global IN ('impaye', 'non_inscrit')
            ";

            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $r) {
                $stats['total']++;
                if ($r['statut_global'] === 'impaye') {
                    $stats['impayes']++;
                    $stats['montant_impaye'] += (float)$r['reste'];
                } elseif ($r['statut_global'] === 'non_inscrit') {
                    $stats['non_inscrits']++;
                }
            }
        } catch (PDOException $e) {
            // En cas d'erreur, retourner des stats à 0
        }

        return $stats;
    }
}