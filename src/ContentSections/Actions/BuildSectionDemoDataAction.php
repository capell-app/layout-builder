<?php

declare(strict_types=1);

namespace Capell\ContentSections\Actions;

use Capell\ContentSections\Data\SectionDefinitionData;
use Capell\ContentSections\Support\SectionRegistry;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use stdClass;

/**
 * @method static array{definition: SectionDefinitionData, asset: stdClass, title: string, summary: string, meta: array<array-key, mixed>, linkText: string|null, url: string|null} run(string $key)
 */
class BuildSectionDemoDataAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array{definition: SectionDefinitionData, asset: stdClass, title: string, summary: string, meta: array<string, mixed>, linkText: string|null, url: string|null}
     */
    public function handle(string $key): array
    {
        $registry = resolve(SectionRegistry::class);

        if ($registry->all() === []) {
            RegisterDefaultSectionsAction::run($registry);
        }

        $definition = $registry->get($key);

        if (! $definition instanceof SectionDefinitionData) {
            throw new InvalidArgumentException(sprintf('section [%s] is not registered.', $key));
        }

        $asset = new stdClass;
        $label = $this->fallbackLabel($definition->label, $definition->key);
        $description = $this->fallbackDescription($definition->description, $definition->key);

        $asset->name = $label;

        return [
            'definition' => $definition,
            'asset' => $asset,
            'title' => $label,
            'summary' => $description,
            'meta' => $this->meta($definition->key),
            'linkText' => $definition->key === 'call_to_action' ? $this->demoText('call_to_action.link_text', 'Start a project') : null,
            'url' => $definition->key === 'call_to_action' ? '#' : null,
        ];
    }

    private function fallbackLabel(string $value, string $key): string
    {
        if (! str_starts_with($value, 'capell-layout-builder::sections.section.')) {
            return $value;
        }

        return match ($key) {
            'call_to_action' => 'Call to Action',
            default => str($key)
                ->replace('_', ' ')
                ->title()
                ->toString(),
        };
    }

    private function fallbackDescription(string $value, string $key): string
    {
        if (! str_starts_with($value, 'capell-layout-builder::sections.section.')) {
            return $value;
        }

        return match ($key) {
            'content' => $this->demoText('content.summary', 'Reusable rich text content.'),
            'hero' => $this->demoText('hero.summary', 'Introductory content for a page or section.'),
            default => '',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(string $key): array
    {
        return match ($key) {
            'accordion' => [
                'items' => [
                    ['heading' => $this->demoText('accordion.items.publishing.heading', 'How quickly can editors update content?'), 'content' => $this->demoText('accordion.items.publishing.content', '<p>Editors can update reusable panels once and reuse them across pages.</p>')],
                    ['heading' => $this->demoText('accordion.items.ordering.heading', 'Can panels be reordered?'), 'content' => $this->demoText('accordion.items.ordering.content', '<p>Yes. Repeaters support cloning, collapsing, and manual ordering.</p>')],
                ],
                'first_open' => true,
            ],
            'comparison' => [
                'columns' => [
                    ['heading' => 'Starter', 'description' => 'For small sites'],
                    ['heading' => 'Growth', 'description' => 'For busy teams', 'highlighted' => true],
                    ['heading' => 'Enterprise', 'description' => 'For complex estates'],
                ],
                'rows' => [
                    ['label' => 'Reusable sections', 'values' => '12|Unlimited|Unlimited'],
                    ['label' => 'Editor roles', 'values' => 'Basic|Advanced|Custom'],
                    ['label' => 'Support', 'values' => 'Community|Priority|Dedicated'],
                ],
            ],
            'counter' => [
                'counters' => [
                    ['value' => '42', 'suffix' => '%', 'label' => 'Faster publishing', 'description' => 'Average reduction in edit-to-live time.', 'icon' => 'heroicon-o-bolt'],
                    ['prefix' => '+', 'value' => '18', 'label' => 'Reusable sections', 'description' => 'Popular section patterns ready for editors.', 'icon' => 'heroicon-o-square-3-stack-3d'],
                    ['value' => '99.9', 'suffix' => '%', 'label' => 'Availability', 'description' => 'Designed for production CMS workloads.', 'icon' => 'heroicon-o-chart-bar'],
                ],
                'animate' => true,
            ],
            'table' => [
                'caption' => 'Editorial workflow comparison',
                'headers' => [
                    ['label' => 'Workflow'],
                    ['label' => 'Owner'],
                    ['label' => 'SLA'],
                ],
                'rows' => [
                    ['cells' => 'Draft review|Content lead|1 day'],
                    ['cells' => 'Legal approval|Compliance|2 days'],
                    ['cells' => 'Publish|Editor|Same day'],
                ],
            ],
            'tabs' => [
                'tabs' => [
                    ['label' => 'Plan', 'icon' => 'heroicon-o-map', 'content' => '<p>Collect requirements and choose the content model.</p>'],
                    ['label' => 'Build', 'icon' => 'heroicon-o-wrench-screwdriver', 'content' => '<p>Create widgets, seed examples, and wire frontend rendering.</p>'],
                    ['label' => 'Publish', 'icon' => 'heroicon-o-rocket-launch', 'content' => '<p>Preview, approve, and ship the page with confidence.</p>'],
                ],
            ],
            'features' => [
                'features' => [
                    ['heading' => 'Reusable patterns', 'description' => 'Build once and place the section wherever it belongs.', 'icon' => 'heroicon-o-squares-2x2', 'url' => '#'],
                    ['heading' => 'Editor friendly', 'description' => 'Clear fields and labels keep daily publishing simple.', 'icon' => 'heroicon-o-pencil-square', 'url' => '#'],
                    ['heading' => 'Frontend ready', 'description' => 'Renderers expose the fields editors configure.', 'icon' => 'heroicon-o-computer-desktop', 'url' => '#'],
                ],
                'columns' => '3',
            ],
            'logos' => [
                'logos' => [
                    ['name' => 'Northstar', 'url' => '#'],
                    ['name' => 'Brightline', 'url' => '#'],
                    ['name' => 'Oak & Co', 'url' => '#'],
                    ['name' => 'Signal Works', 'url' => '#'],
                ],
                'columns' => '4',
            ],
            'pricing' => [
                'plans' => [
                    ['name' => 'Launch', 'price' => '$49', 'period' => 'mo', 'description' => 'For small editorial teams.', 'features' => "Core widgets\nBasic publishing\nEmail support", 'action_label' => 'Choose Launch', 'action_url' => '#'],
                    ['name' => 'Scale', 'price' => '$149', 'period' => 'mo', 'description' => 'For growing content operations.', 'features' => "All widgets\nApprovals\nPriority support", 'action_label' => 'Choose Scale', 'action_url' => '#', 'highlighted' => true],
                    ['name' => 'Enterprise', 'price' => 'Custom', 'description' => 'For multi-site CMS programmes.', 'features' => "Custom workflows\nDedicated support\nSecurity review", 'action_label' => 'Talk to us', 'action_url' => '#'],
                ],
            ],
            'stats' => [
                'stats' => [
                    ['value' => '18', 'label' => 'Widget types', 'description' => 'Useful defaults without a bloated package.'],
                    ['value' => '4', 'label' => 'Editor states', 'description' => 'Draft, preview, approve, and publish flows.'],
                    ['value' => '100%', 'label' => 'Reusable', 'description' => 'Sections can be shared across pages.'],
                    ['value' => '0', 'label' => 'Pro bundle', 'description' => 'Advanced widgets stay in optional packages.'],
                ],
                'columns' => '4',
            ],
            'team' => [
                'members' => [
                    ['name' => 'Alex Morgan', 'role' => 'Content Lead', 'bio' => 'Owns the editorial model and publishing standards.', 'url' => '#'],
                    ['name' => 'Priya Shah', 'role' => 'UX Designer', 'bio' => 'Turns reusable widgets into clear content patterns.', 'url' => '#'],
                    ['name' => 'Jamie Lee', 'role' => 'Engineer', 'bio' => 'Keeps the admin and frontend rendering dependable.', 'url' => '#'],
                ],
                'columns' => '3',
            ],
            'timeline' => [
                'milestones' => [
                    ['date' => 'Week 1', 'heading' => 'Audit', 'description' => 'Identify reusable content patterns.'],
                    ['date' => 'Week 2', 'heading' => 'Configure', 'description' => 'Create types and editor fields.'],
                    ['date' => 'Week 3', 'heading' => 'Launch', 'description' => 'Capture screenshots and verify frontend output.'],
                ],
            ],
            'faq' => [
                'questions' => [
                    ['question' => 'Can FAQ content be reused?', 'answer' => '<p>Yes. The widget stores reusable question and answer pairs.</p>'],
                    ['question' => 'Is it separate from Accordion?', 'answer' => '<p>It shares the same pattern but uses FAQ-oriented labels and defaults.</p>'],
                ],
                'first_open' => true,
            ],
            'divider' => [
                'style' => 'dots',
                'spacing' => 'md',
            ],
            'call_to_action' => [
                'alignment' => 'center',
                'color' => 'primary',
                'actions' => [
                    ['label' => $this->demoText('call_to_action.actions.primary', 'Start a project'), 'url' => '#', 'style' => 'primary'],
                    ['label' => $this->demoText('call_to_action.actions.secondary', 'View examples'), 'url' => '#', 'style' => 'secondary'],
                ],
            ],
            'hero' => [
                'alignment' => 'center',
                'color' => 'primary',
            ],
            'testimonial' => [
                'quote' => 'Capell gives our editors the right amount of structure without slowing them down.',
                'author' => 'Morgan Ellis',
                'role' => 'Digital Director',
            ],
            default => [],
        };
    }

    private function demoText(string $key, string $fallback): string
    {
        $translationKey = 'capell-layout-builder::sections.demo.' . $key;
        $value = __($translationKey);

        return is_string($value) && $value !== $translationKey ? $value : $fallback;
    }
}
