<?php

return [

    'enabled' =>
        env(
            'CRM_BACKUP_ENABLED',
            false
        ),

    'time' =>
        env(
            'CRM_BACKUP_TIME',
            '02:30'
        ),

    'timezone' =>
        env(
            'CRM_BACKUP_TIMEZONE',
            'Asia/Kolkata'
        ),

    'temp_dir' =>
        env('CRM_BACKUP_TEMP_DIR')
        ?: storage_path(
            'app/private/crm-backups'
        ),

    'include_env' =>
        env(
            'CRM_BACKUP_INCLUDE_ENV',
            false
        ),

    'delete_local_after_upload' =>
        env(
            'CRM_BACKUP_DELETE_LOCAL_AFTER_UPLOAD',
            true
        ),

    /*
     * Phase 2B protections.
     *
     * encryption_password: AES-256 ZIP passphrase. Kept only in the
     * environment / secret store, never inside an archive or manifest.
     * require_encryption: refuse to create or upload unencrypted backups.
     * include_storage: also archive persistent business documents under
     * storage/app (receipts, invoice PDFs and versions, uploads). Opt-in
     * until production disk space and Drive quota are confirmed.
     */
    'encryption_password' =>
        env('CRM_BACKUP_ENCRYPTION_PASSWORD'),

    'require_encryption' =>
        env('CRM_BACKUP_REQUIRE_ENCRYPTION', false),

    'include_storage' =>
        env('CRM_BACKUP_INCLUDE_STORAGE', false),

    'storage_root' =>
        env('CRM_BACKUP_STORAGE_ROOT') ?: storage_path('app'),

    // Relative to storage_root: never re-archive earlier backups or temp data.
    'storage_exclude' => [
        'private/crm-backups',
    ],

    // Defaults to the application base path.
    'code_root' =>
        env('CRM_BACKUP_CODE_ROOT'),

    /*
     * Optional executable override.
     *
     * Normally leave these blank and let
     * BackupCrm auto-detect them.
     */
    'pg_dump_binary' =>
        env(
            'CRM_BACKUP_PG_DUMP_BINARY'
        ),

    'mysqldump_binary' =>
        env(
            'CRM_BACKUP_MYSQLDUMP_BINARY'
        ),

];
