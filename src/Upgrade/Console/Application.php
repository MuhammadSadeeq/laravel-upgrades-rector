<?php

declare(strict_types=1);

namespace MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console;

use MuhammadSadeeq\LaravelUpgradesRector\PackageInfo;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\AdviseCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\CodeCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ContinueCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\DepsCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\PlanCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\PostCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ReportCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\SkeletonCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\ToCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\Console\Command\VerifyCommand;
use MuhammadSadeeq\LaravelUpgradesRector\Upgrade\SupportPolicy;
use Symfony\Component\Console\Application as SymfonyApplication;

final class Application extends SymfonyApplication
{
    public const NAME = 'Laravel Upgrade';

    public const VERSION = PackageInfo::VERSION;

    public function __construct(
        ?UpgradeRuntimeInterface $runtime = null,
        ?SingleStepRuntimeInterface $stepRuntime = null,
        ?SupportPolicy $supportPolicy = null,
    ) {
        parent::__construct(self::NAME, self::VERSION);

        $runtime ??= new UpgradeRuntimeFactory;
        $stepRuntime ??= $runtime instanceof SingleStepRuntimeInterface
            ? $runtime
            : new UpgradeRuntimeFactory;
        $supportPolicy ??= SupportPolicy::default();
        $versionDetector = new ProjectVersionDetector;

        // Symfony 8 removed add(); addCommands() exists on every supported release.
        $this->addCommands([
            new ContinueCommand($runtime, $supportPolicy),
            new DepsCommand($supportPolicy, $versionDetector),
            new SkeletonCommand($stepRuntime, $versionDetector, $supportPolicy),
            new CodeCommand($stepRuntime, $versionDetector, $supportPolicy),
            new AdviseCommand($stepRuntime, $versionDetector, $supportPolicy),
            new PostCommand($stepRuntime, $versionDetector, $supportPolicy),
            new VerifyCommand($stepRuntime, $versionDetector, $supportPolicy),
            new ToCommand($runtime, $versionDetector, supportPolicy: $supportPolicy),
            new PlanCommand($runtime, $versionDetector, supportPolicy: $supportPolicy),
            new ReportCommand,
        ]);
    }
}
