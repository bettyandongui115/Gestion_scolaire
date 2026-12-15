<?php
// Script pour appliquer le style unifié à tous les fichiers admin_*.php
// Ce script remplace les styles CSS inline par un lien vers unified_style.css

$directory = __DIR__;
$css_file = 'unified_style.css';

// Liste des fichiers à traiter
$files_to_process = glob($directory . '/admin_*.php');

foreach ($files_to_process as $file) {
    echo "Traitement de : " . basename($file) . "\n";
    
    $content = file_get_contents($file);
    
    // Vérifier si le fichier contient déjà le lien vers unified_style.css
    if (strpos($content, 'unified_style.css') !== false) {
        echo "  -> Déjà traité, ignoré\n";
        continue;
    }
    
    // Pattern pour remplacer les blocs <style> CSS par le lien vers unified_style.css
    $pattern = '/<style>.*?<\/style>/s';
    
    // Remplacer le premier bloc <style> par le lien CSS
    $replacement = '<link href="unified_style.css" rel="stylesheet">' . "\n    <style>\n        /* Styles spécifiques pour " . basename($file) . " */\n        /* Ajoutez ici les ajustements spécifiques si nécessaire */\n    </style>";
    
    $new_content = preg_replace($pattern, $replacement, $content, 1);
    
    if ($new_content !== null && $new_content !== $content) {
        file_put_contents($file, $new_content);
        echo "  -> Succès\n";
    } else {
        echo "  -> Aucun changement nécessaire ou erreur\n";
    }
}

echo "\nTerminé !\n";
echo "Fichiers traités : " . count($files_to_process) . "\n";
?>