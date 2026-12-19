<?php

declare(strict_types=1);

use Capell\BlockLibrary\Support\BlockRegistry;
use Capell\ContentSections\Contracts\SectionDefinitionProvider;
use Capell\ContentSections\Data\SectionDefinitionData;
use Capell\ContentSections\Enums\ResourceEnum;
use Capell\ContentSections\Filament\Configurators\Sections\AccordionSectionConfigurator;
use Capell\ContentSections\Providers\ContentSectionsServiceProvider;
use Capell\ContentSections\Support\SectionRegistry;
use Capell\Core\Events\InstalledRuntimeRefreshed;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\InstalledRuntimeParity;
use Capell\Tests\Support\InstalledRuntimeReceiptWitness;
use Capell\Tests\Support\InstalledRuntimeState;
use Capell\Tests\Support\InstalledRuntimeTestCase;

it('bootstraps the section registry only once when package boot is repeated', function (): void {
    app()->forgetInstance(SectionRegistry::class);

    $provider = new ContentSectionsServiceProvider(app());
    $provider->register();
    $provider->boot();
    $provider->callBootedCallbacks();

    $registry = app()->make(SectionRegistry::class);
    $registeredSections = $registry->all();

    $provider->boot();
    $provider->callBootedCallbacks();

    expect($registeredSections)->not->toBeEmpty()
        ->and($registry->all())->toBe($registeredSections)
        ->and(app()->make(SectionRegistry::class)->all())->toBe($registeredSections);
});

it('keeps content blocks resolvable after registering the provider again', function (): void {
    $blocks = app()->make(BlockRegistry::class)->all();
    expect($blocks)->toHaveKey('section.content');

    $provider = new ContentSectionsServiceProvider(app());
    $provider->register();
    $provider->boot();
    $provider->callBootedCallbacks();

    app()->forgetInstance(BlockRegistry::class);

    expect(app()->make(BlockRegistry::class)->all())->toEqual($blocks);
});

it('contributes the section resource once during installed boot', function (): void {
    InstalledRuntimeState::run(function (): void {
        $app = InstalledRuntimeTestCase::boot(InstalledRuntimeParity::manifest('layout-builder'), true);

        expect(array_filter(
            $app->make(InstalledRuntimeReceiptWitness::class)->emissions(),
            static fn (array $emission): bool => $emission[2] === ResourceEnum::Section->value,
        ))->toHaveCount(1);
    });
});

// A package that activates after Content Sections, in the same boot or on a later install,
// tags its provider once the registry already exists.
it('registers a section provider tagged after the registry was built', function (): void {
    $registry = app()->make(SectionRegistry::class);
    $blocks = app()->make(BlockRegistry::class);
    app()->instance('tests.late-section-provider', new class implements SectionDefinitionProvider
    {
        public function definitions(): iterable
        {
            return [new SectionDefinitionData(
                key: 'late-note',
                label: 'Late note',
                description: 'A section from a package that activated later.',
                icon: 'heroicon-o-book-open',
                group: 'main',
                configurator: AccordionSectionConfigurator::class,
                component: 'tests.late-note',
            )];
        }
    });
    app()->tag(['tests.late-section-provider'], SectionDefinitionProvider::TAG);

    event(new InstalledRuntimeRefreshed(CapellCore::getPackage('capell-app/layout-builder')));
    event(new InstalledRuntimeRefreshed(CapellCore::getPackage('capell-app/layout-builder')));

    expect($registry->get('late-note')?->label)->toBe('Late note')
        ->and(array_keys($registry->all()))->toContain('late-note', 'accordion')
        ->and($blocks->has('section.late-note'))->toBeTrue();
});
