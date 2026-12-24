<?php

return [
    'sources' => 'Quellen',
    'sources_help' => 'Woher Dateien kommen dürfen. Eine Quelle, die für das ganze Panel abgeschaltet ist, bleibt aus.',
    'sources.panel' => 'Anderes Panel',
    'sources.sftp' => 'SFTP',
    'sources.ftp' => 'FTP',
    'sources.archive' => 'Archiv von einer Adresse',
    'sources.git' => 'Git-Repository',
    'size' => 'Größter Import',
    'size_help' => 'Wie viel ein Import bringen darf. 0: keine Grenze durch den Plan. Bei Archiv oder Git ist die Größe erst beim Laden bekannt: Dort stoppt er, und was angekommen ist, bleibt.',
    'daily' => 'Importe pro Tag',
    'daily_help' => 'Wie viele Importe ein Server in 24 Stunden beginnen darf. 0: unbegrenzt. Nur vergleichen zählt nicht, das Fortsetzen eines gezählten auch nicht.',
    'closing.stays' => 'Ein laufender Import wird beendet. Gespeicherte Orte und die Liste bleiben; Neues kann nicht gestartet werden.',
];
