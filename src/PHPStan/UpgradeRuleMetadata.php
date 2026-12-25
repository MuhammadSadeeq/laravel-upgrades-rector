<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\PHPStan;

use LogicException;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Report\Finding;

/**
 * Canonical metadata for package-produced Laravel upgrade advisories.
 *
 * RuleError metadata crosses the PHPStan process boundary through
 * JsonErrorFormatter. Keeping the severity and guide registry here prevents
 * individual rules from silently producing incomplete report findings.
 */
final class UpgradeRuleMetadata
{
    /**
     * @var array<string, array{severity: string, guideUrl: string}>
     */
    private const RULES = [
        'columnChangeRequiresModifiers' => ['severity' => Finding::SEVERITY_HIGH, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#modifying-columns'],
        'eloquentCastsMethodConflict' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#eloquent-model-casts-method'],
        'schemaGetColumnType' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#get-column-types'],
        'doctrineRemovedMethods' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#doctrine-dbal-removal'],
        'authenticationExceptionRedirectTo' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#the-authentication-exception-class'],
        'enumerableDumpSignature' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#the-enumerable-contract'],
        'emailVerificationAutoRegistration' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#email-verification-notification-on-registration'],
        'publishesConfigAppProviders' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#publishing-service-providers'],
        'passwordRehashCustomColumn' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#password-rehashing'],
        'cashierSubscriptionCancelEndsTrial' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://github.com/laravel/cashier-stripe/blob/15.x/UPGRADE.md'],
        'passportRoutesRemoved' => ['severity' => Finding::SEVERITY_HIGH, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#passport'],
        'carbonUntypedDiff' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'carbonFormatLocalized' => ['severity' => Finding::SEVERITY_HIGH, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'afterCommitWithSyncQueue' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#synchronous-jobs-in-database-transactions'],
        'mariaDbUuidColumn' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#dedicated-mariadb-driver'],
        'floatPrecisionDropped' => ['severity' => Finding::SEVERITY_HIGH, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#floating-point-types'],
        'spatialGeographyReview' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/11.x/upgrade#spatial-types'],
        'diffForHumansOptions' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'carbonIntervalFloat' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'setTestNowCopySemantics' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'carbonIntervalEmptyDefault' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'carbonSignedFloatDiffAlias' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'carbonNumericString' => ['severity' => Finding::SEVERITY_HIGH, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'carbonDecimalUnit' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://carbon.nesbot.com/guide/getting-started/migration.html'],
        'hasUuidsNowV7' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#models-and-uuidv7'],
        'blueprintConstructorConnection' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#database-constructor-signature-changes'],
        'grammarConstructor' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#database-constructor-signature-changes'],
        'databaseTokenRepositoryExpires' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#updated-databasetokenrepository-constructor-signature'],
        'concurrencyRunKeyedResults' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#concurrency-result-index-mapping'],
        'containerDefaultParameter' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#container-class-dependency-resolution'],
        'imageRuleExcludesSvg' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#image-validation'],
        'mergeIfMissingDotKeys' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#nested-array-request-merging'],
        'schemaInspectionAllSchemas' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#multi-schema-database-inspecting'],
        'localDiskDefaultRoot' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/12.x/upgrade#local-filesystem-disk-default-root-path'],
        'containerCallNullableDefault' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#containercall-and-nullable-class-defaults'],
        'upsertEmptyUniqueBy' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#database-upsert-mariadb-mysql'],
        'deleteJoinOrderLimit' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#mysql-delete-queries-with-join-order-by-and-limit'],
        'modelBootInstantiation' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#model-booting-and-nested-instantiation'],
        'morphPivotTableName' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#polymorphic-pivot-table-name-generation'],
        'queuedJobEloquentCollection' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#collection-model-serialization-restores-eager-loaded-relations'],
        'queuedNotificationMissingModels' => ['severity' => Finding::SEVERITY_INFO, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#queued-notifications-and-missing-models'],
        'jobAttemptedExceptionType' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#jobattempted-event-exception-payload'],
        'managerExtendBinding' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#manager-extend-callback-binding'],
        'withScheduleTiming' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#withscheduling-registration-timing'],
        'strFactoryReset' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#str-factories-reset-between-tests'],
        'jsFromUnicode' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#jsfrom-uses-unescaped-unicode-by-default'],
        'passwordResetSubject' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#default-password-reset-subject'],
        'paginationDefaultView' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#pagination-bootstrap-view-names'],
        'arrayFirstLastPolyfill' => ['severity' => Finding::SEVERITY_LOW, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#symfony-polyfill'],
        'nestedWhereGlobalScope' => ['severity' => Finding::SEVERITY_MEDIUM, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#global-scope-removal-in-nested-where-conditions'],
        'localScopeRemovesGlobalScope' => ['severity' => Finding::SEVERITY_INFO, 'guideUrl' => 'https://laravel.com/docs/13.x/upgrade#global-scope-removal-in-nested-where-conditions'],
    ];

    /** @return array{severity: string, guideUrl: string} */
    public static function forIdentifier(string $identifier): array
    {
        $ruleId = str_starts_with($identifier, 'laravelUpgrade.')
            ? substr($identifier, strlen('laravelUpgrade.'))
            : $identifier;

        if (! isset(self::RULES[$ruleId])) {
            throw new LogicException(sprintf('No metadata is registered for Laravel upgrade rule "%s".', $identifier));
        }

        return self::RULES[$ruleId];
    }

    /**
     * @param  array<string, mixed>  $existing
     * @return array<string, mixed>
     */
    public static function forError(string $identifier, array $existing = []): array
    {
        $defaults = self::forIdentifier($identifier);
        $severity = $existing['severity'] ?? null;
        $confidence = $existing['confidence'] ?? null;

        $existing['severity'] = is_string($severity) && in_array($severity, [
            Finding::SEVERITY_HIGH,
            Finding::SEVERITY_MEDIUM,
            Finding::SEVERITY_LOW,
            Finding::SEVERITY_INFO,
        ], true) ? $severity : $defaults['severity'];
        $existing['guideUrl'] = $defaults['guideUrl'];
        $existing['confidence'] = is_string($confidence) && in_array($confidence, ['high', 'medium', 'low'], true)
            ? $confidence
            : 'high';

        return $existing;
    }

    /** @return list<string> */
    public static function registeredRuleIds(): array
    {
        return array_keys(self::RULES);
    }
}
