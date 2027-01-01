<?php
// Copiez ce fichier sous le nom config.php, puis remplissez-le.
return [
    // Base de données (OVH : Hébergements > Bases de données).
    'db_host' => '<HOTE_MYSQL>',
    'db_port' => 3306,
    'db_name' => '<NOM_BASE>',
    'db_user' => '<UTILISATEUR>',
    'db_pass' => '<MOT_DE_PASSE>',

    // À donner aux copains : permet de créer une room et d'ajouter des questions.
    'code_copains' => '<CODE_COPAINS>',

    // Pour vous seul : permet aussi de voir et supprimer les questions.
    'code_admin' => '<CODE_ADMIN>',
];
