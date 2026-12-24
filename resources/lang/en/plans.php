<?php

return [
    'sources' => 'Sources',
    'sources_help' => 'Where files may come from. A source that is also switched off for the whole panel stays off.',
    'sources.panel' => 'Another panel',
    'sources.sftp' => 'SFTP',
    'sources.ftp' => 'FTP',
    'sources.archive' => 'Archive from an address',
    'sources.git' => 'Git repository',
    'size' => 'Largest import',
    'size_help' => 'How much one import may bring. 0: no limit of the plan. With an archive or git the size is only known while it arrives: it stops there, and what has arrived stays.',
    'daily' => 'Imports per day',
    'daily_help' => 'How many imports a server may start within 24 hours. 0: no limit. Comparing only does not count, nor does going on with one that was counted.',
    'closing.stays' => 'An import that is running finishes. Saved places and the list stay; nothing new can be started.',
];
