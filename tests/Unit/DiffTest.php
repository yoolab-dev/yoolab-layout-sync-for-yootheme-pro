<?php

declare(strict_types=1);

use LayoutSync\Diff;

$tree = static fn(string $text, string $name = 'Panel') => [
    'name' => $name,
    'layout' => ['type' => 'layout', 'children' => [
        ['type' => 'section', 'props' => [], 'children' => [
            ['type' => 'row', 'children' => [
                ['type' => 'column', 'children' => [
                    ['type' => 'headline', 'props' => ['content' => $text]],
                ]],
            ]],
        ]],
    ]],
];

it('labels a changed prop the way the builder shows the tree, without a layout prefix', function () use ($tree) {
    $diff = Diff::compute($tree('Hello v2'), $tree('Hello v1'));

    expect($diff['total'])->toBe(1)
        ->and($diff['changes'][0])->toBe([
            'label' => 'Section 1 › Row 1 › Column 1 › Headline 1 · content',
            'op' => 'changed',
            'before' => 'Hello v2',
            'after' => 'Hello v1',
        ]);
});

it('uses element titles from YOOtheme when given', function () use ($tree) {
    $diff = Diff::compute($tree('a'), $tree('b'), 50, ['headline' => 'Heading']);

    expect($diff['changes'][0]['label'])->toBe('Section 1 › Row 1 › Column 1 › Heading 1 · content');
});

it('reports added and removed elements as whole elements', function () {
    $col = static fn(array $kids) => ['type' => 'column', 'children' => $kids];
    $h = ['type' => 'headline', 'props' => ['content' => 'x']];
    $diff = Diff::compute($col([$h]), $col([$h, ['type' => 'button', 'props' => []]]));

    expect($diff['changes'])->toBe([['label' => 'Button 1', 'op' => 'added', 'before' => '', 'after' => 'Button 1']]);
});

it('shows a custom node name', function () {
    $s = static fn(string $c) => ['type' => 'layout', 'children' => [['type' => 'section', 'name' => 'Hero', 'props' => ['style' => $c]]]];

    expect(Diff::compute($s('default'), $s('muted'))['changes'][0]['label'])->toBe('Section “Hero” · style');
});

it('diffs plain keyed values (settings groups)', function () {
    $diff = Diff::compute(['layout' => 'stacked', 'sticky' => true], ['layout' => 'horizontal']);

    expect(array_column($diff['changes'], 'label'))->toBe(['layout', 'sticky'])
        ->and($diff['changes'][1]['op'])->toBe('removed');
});

it('strips markup and truncates long values', function () {
    $diff = Diff::compute(['t' => '<p>' . str_repeat('a', 200) . '</p>'], ['t' => 'b']);

    expect(mb_strlen($diff['changes'][0]['before']))->toBe(90)
        ->and($diff['changes'][0]['before'])->not->toContain('<p>');
});

it('caps the number of changes but reports the total', function () {
    $a = array_fill_keys(range(1, 80), 'x');
    $diff = Diff::compute($a, array_fill_keys(range(1, 80), 'y'), 50);

    expect($diff['changes'])->toHaveCount(50)->and($diff['total'])->toBe(80);
});

it('reports nothing for equal values', function () use ($tree) {
    expect(Diff::compute($tree('a'), $tree('a')))->toBe(['changes' => [], 'total' => 0]);
});

it('reports an element that goes, one replaced by another kind, a node that gets a name or another one', function () {
    $col = static fn(array $kids, ?string $name = null) => ['type' => 'column', 'children' => $kids] + ($name === null ? [] : ['name' => $name]);
    $h = ['type' => 'headline', 'props' => ['content' => 'x']];
    $button = ['type' => 'button', 'name' => 'Buy', 'props' => []];
    $custom = ['type' => 'my_own-element', 'props' => []];

    expect(Diff::compute($col([$h, $button]), $col([$h]))['changes'])->toBe([['label' => 'Button “Buy”', 'op' => 'removed', 'before' => 'Button “Buy”', 'after' => '']])
        ->and(Diff::compute($col([$h]), $col([$custom]))['changes'])->toBe([['label' => 'My Own Element 1', 'op' => 'changed', 'before' => 'Headline 1', 'after' => 'My Own Element 1']])
        ->and(Diff::compute($col([$h]), $col([$h], 'Left'))['changes'])->toBe([['label' => 'name', 'op' => 'added', 'before' => '', 'after' => 'Left']])
        ->and(Diff::compute($col([$h], 'Left'), $col([$h], 'Right'))['changes'])->toBe([['label' => 'name', 'op' => 'changed', 'before' => 'Left', 'after' => 'Right']])
        ->and(Diff::compute($col([$h, $h]), $col([$h, ['type' => 'headline', 'props' => ['content' => 'y']]]))['changes'])->toBe([['label' => 'Headline 2 · content', 'op' => 'changed', 'before' => 'x', 'after' => 'y']]);
});

it('reports a setting that comes, one that goes, and a value of another kind, each with its whole text', function () {
    expect(Diff::compute(['a' => 1], ['a' => 1, 'b' => ['x' => '/p']])['changes'])->toBe([['label' => 'b', 'op' => 'added', 'before' => '', 'after' => '{"x":"/p"}']])
        ->and(Diff::compute(['menu' => ['a' => 1, 'b' => 'ü']], ['menu' => ['a' => 1]])['changes'])->toBe([['label' => 'menu · b', 'op' => 'removed', 'before' => 'ü', 'after' => '']])
        ->and(Diff::compute('  <b>old</b> ', ['list'])['changes'])->toBe([['label' => '(value)', 'op' => 'changed', 'before' => 'old', 'after' => '["list"]']])
        ->and(Diff::compute(null, 'new')['changes'])->toBe([['label' => '(value)', 'op' => 'added', 'before' => '', 'after' => 'new']])
        ->and(Diff::compute(['layout' => 'stacked'], ['layout' => 'horizontal'])['changes'][0]['label'])->toBe('layout');
});

it('cuts a value after 89 letters and marks the cut; 90 letters stay whole', function () {
    $text = static fn(int $n) => Diff::compute(['t' => 'a'], ['t' => str_repeat('ä', $n)])['changes'][0]['after'];

    expect($text(90))->toBe(str_repeat('ä', 90))
        ->and($text(91))->toBe(str_repeat('ä', 89) . '…')
        ->and(Diff::compute(['a' => 1, 'b' => 2], ['a' => 2, 'b' => 3])['total'])->toBe(2);
});
