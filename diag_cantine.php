<?php
// diag_cantine.php — À SUPPRIMER après usage
require_once 'database.php';

header('Content-Type: text/html; charset=utf-8');
echo "<style>body{font-family:monospace;padding:20px;background:#f5f5f5;} h2{color:#1E3A8A;} table{border-collapse:collapse;margin:10px 0;background:#fff;} th,td{border:1px solid #ccc;padding:6px 10px;font-size:13px;} th{background:#1E3A8A;color:#fff;} .ok{color:green;font-weight:bold;} .no{color:red;}</style>";

echo "<h1>🔍 Diagnostic des tables CSHA</h1>";

// 1. Toutes les tables
echo "<h2>1. Toutes les tables de la base</h2><table><tr><th>#</th><th>Nom de la table</th></tr>";
$tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $i => $t) {
    $highlight = (stripos($t, 'cantine') !== false || stripos($t, 'abo') !== false || stripos($t, 'repas') !== false || stripos($t, 'resto') !== false || stripos($t, 'menu') !== false)
        ? 'style="background:#FEF3C7;font-weight:bold;"' : '';
    echo "<tr $highlight><td>" . ($i+1) . "</td><td>$t</td></tr>";
}
echo "</table>";

// 2. Recherche ciblée
echo "<h2>2. Tables contenant 'cantine', 'abo', 'repas', 'resto', 'menu', 'nutrition'</h2>";
$mots = ['cantine','abo','repas','resto','menu','nutrition','aliment'];
$trouvees = [];
foreach ($tables as $t) {
    foreach ($mots as $m) {
        if (stripos($t, $m) !== false) { $trouvees[] = $t; break; }
    }
}
if (empty($trouvees)) {
    echo "<p class='no'>❌ Aucune table trouvée. Le module cantine n'est peut-être pas encore créé, ou utilise un nom très différent.</p>";
} else {
    echo "<p class='ok'>✅ Tables trouvées : " . implode(', ', $trouvees) . "</p>";
}

// 3. Structure détaillée de chaque table trouvée
foreach ($trouvees as $t) {
    echo "<h2>3. Structure de <code>$t</code></h2><table>";
    echo "<tr><th>Colonne</th><th>Type</th><th>Null</th><th>Clé</th><th>Défaut</th></tr>";
    $cols = $pdo->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($cols as $c) {
        echo "<tr><td>{$c['Field']}</td><td>{$c['Type']}</td><td>{$c['Null']}</td><td>{$c['Key']}</td><td>{$c['Default']}</td></tr>";
    }
    echo "</table>";

    // Compter les lignes
    try {
        $cnt = $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
        echo "<p>Nombre de lignes : <strong>$cnt</strong></p>";

        // Aperçu 3 lignes
        if ($cnt > 0) {
            echo "<details><summary>Voir 3 lignes d'exemple</summary><pre>";
            $sample = $pdo->query("SELECT * FROM `$t` LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
            print_r($sample);
            echo "</pre></details>";
        }
    } catch (PDOException $e) {
        echo "<p class='no'>Erreur : " . htmlspecialchars($e->getMessage()) . "</p>";
    }
}

// 4. Structure de 'paiements' pour comparaison
echo "<h2>4. Structure de <code>paiements</code> (pour comparaison)</h2><table><tr><th>Colonne</th><th>Type</th></tr>";
foreach ($pdo->query("SHOW COLUMNS FROM paiements")->fetchAll(PDO::FETCH_ASSOC) as $c) {
    echo "<tr><td>{$c['Field']}</td><td>{$c['Type']}</td></tr>";
}
echo "</table>";

echo "<p style='margin-top:30px;color:#999;'>⚠️ Supprimez ce fichier une fois le diagnostic terminé.</p>";