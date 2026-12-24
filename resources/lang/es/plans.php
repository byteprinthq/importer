<?php

return [
    'sources' => 'Orígenes',
    'sources_help' => 'De dónde pueden venir los archivos. Un origen desactivado en todo el panel sigue desactivado.',
    'sources.panel' => 'Otro panel',
    'sources.sftp' => 'SFTP',
    'sources.ftp' => 'FTP',
    'sources.archive' => 'Archivo comprimido desde una dirección',
    'sources.git' => 'Repositorio Git',
    'size' => 'Importación más grande',
    'size_help' => 'Cuánto puede traer una importación. 0: sin límite del plan. Con un archivo comprimido o git el tamaño solo se conoce al llegar: ahí se detiene y lo que llegó se queda.',
    'daily' => 'Importaciones al día',
    'daily_help' => 'Cuántas importaciones puede iniciar un servidor en 24 horas. 0: sin límite. Solo comparar no cuenta, ni continuar una ya contada.',
    'closing.stays' => 'Una importación en curso termina. Los lugares guardados y la lista se conservan; no se puede iniciar nada nuevo.',
];
