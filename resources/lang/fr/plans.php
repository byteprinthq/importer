<?php

return [
    'sources' => 'Sources',
    'sources_help' => 'D’où les fichiers peuvent venir. Une source désactivée pour tout le panel le reste.',
    'sources.panel' => 'Autre panel',
    'sources.sftp' => 'SFTP',
    'sources.ftp' => 'FTP',
    'sources.archive' => 'Archive depuis une adresse',
    'sources.git' => 'Dépôt Git',
    'size' => 'Import le plus gros',
    'size_help' => 'Ce qu’un import peut apporter. 0 : pas de limite de la formule. Avec une archive ou git, la taille n’est connue qu’à l’arrivée : l’import s’arrête alors, et ce qui est arrivé reste.',
    'daily' => 'Imports par jour',
    'daily_help' => 'Combien d’imports un serveur peut lancer en 24 heures. 0 : sans limite. Comparer seulement ne compte pas, reprendre un import déjà compté non plus.',
    'closing.stays' => 'Un import en cours se termine. Les emplacements enregistrés et la liste restent ; rien de nouveau ne peut être lancé.',
];
