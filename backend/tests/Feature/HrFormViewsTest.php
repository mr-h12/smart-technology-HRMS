<?php

namespace Tests\Feature;

use App\Modules\Pdf\Domain\PdfType;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class HrFormViewsTest extends TestCase
{
    /**
     * The views of the types on the page shell (layout version 2 and later); a type joins when its version moves.
     *
     * @return array<string, array{0: string}>
     */
    public static function formViews(): array
    {
        $views = [];
        foreach (PdfType::cases() as $type) {
            if ($type->templateVersion() >= 2) {
                $views[$type->value] = [dirname(__DIR__, 2).'/resources/views/pdf/'.str_replace('_', '-', $type->value).'.blade.php'];
            }
        }

        return $views;
    }

    #[DataProvider('formViews')]
    public function test_the_form_views_hold_no_run_of_three_periods(string $view): void
    {
        $this->assertDoesNotMatchRegularExpression('/\.{3}/', (string) file_get_contents($view), 'a dotted run comes from a component');
    }

    #[DataProvider('formViews')]
    public function test_every_snapshot_value_prints_inside_a_bdi_or_a_component_attribute(string $view): void
    {
        // The payslip's values print in its sheet component, which the view only places.
        $source = (string) file_get_contents($view).(str_ends_with($view, '/payslip.blade.php')
            ? (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/components/pdf/payslip-sheet.blade.php') : '');
        // A variable the view assigns from the snapshot (`@php($reason = $snapshot['reason'])`) is a snapshot value too.
        preg_match_all('/\$(\w+)\s*=[^;)]*\$snapshot\[/', $source, $aliases);
        $value = implode('|', ['snapshot\[', ...array_map(fn (string $alias): string => $alias.'\b', $aliases[1])]);
        preg_match_all('/(.{0,5})\{\{([^}]*\$(?:'.$value.')[^}]*)\}\}(.{0,6})/u', $source, $echoes, PREG_SET_ORDER);
        preg_match_all('/:[\w-]+="[^"]*\$(?:'.$value.')[^"]*"/u', $source, $attributes);
        $this->assertNotEmpty([...$echoes, ...$attributes[0]], 'no snapshot value in an echo or a component attribute');
        foreach ($echoes as [$echo, $before, , $after]) {
            $this->assertTrue(str_ends_with($before, '<bdi>') && str_starts_with($after, '</bdi>'), "not in a <bdi>: {$echo}");
        }
    }

    #[DataProvider('formViews')]
    public function test_both_form_views_extend_the_page_shell(string $view): void
    {
        $this->assertStringStartsWith("@extends('pdf.page')", (string) file_get_contents($view));
    }

    /** The view prints the salary row from whether the key exists, never from the copy flag. */
    public function test_the_advance_view_never_reads_the_copy_flag(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/pdf/advance-request.blade.php');

        $this->assertStringNotContainsString('shows_pay', $source);
        $this->assertStringNotContainsString('showsPay', $source);
    }

    /** Owner 2026-12-14: a row the system fills carries no dots, filled or blank; only a row written by hand keeps its leader. */
    public function test_a_system_field_prints_its_value_alone_and_no_dots_even_when_blank(): void
    {
        $this->assertSame('<p class="slot v" style="--at: 148.32pt"><span><span class="w">القسم/</span></span></p>',
            Blade::render('<x-pdf.field :at="148.32" label="القسم/" value="" />'));
        $this->assertSame('<p class="slot v" style="--at: 148.32pt"><span><span class="w">القسم/</span> <bdi>اختبار</bdi></span></p>',
            Blade::render('<x-pdf.field :at="148.32" label="القسم/" value="اختبار" />'));
    }

    public function test_a_line_the_system_fills_prints_its_value_alone_and_no_dots_even_when_blank(): void
    {
        foreach (['', 'value=""', ':value="null"'] as $value) {
            $this->assertSame('<p class="line"><span>القسم/</span></p>', Blade::render('<x-pdf.line label="القسم/" '.$value.' />'), $value);
        }
        $this->assertSame('<p class="line"><span>القسم/ <bdi>اختبار</bdi></span></p>', Blade::render('<x-pdf.line label="القسم/" value="اختبار" />'));
    }

    public function test_a_hand_written_line_keeps_its_leader(): void
    {
        $html = Blade::render('<x-pdf.line label="توقيع المالية/" hand />');

        $this->assertMatchesRegularExpression('#^<p class="line"><span>توقيع المالية/</span><span class="fill">&\#8203;<span>\.{5}</span>\.+</span></p>$#u', $html);
    }

    public function test_a_sign_line_prints_its_date_run_at_the_left(): void
    {
        $html = Blade::render('<x-pdf.sign-line label="توقيع الموظف/" />');

        // The grid's second column is the left one on the right-to-left page; each date blank is a dotted run at the default pitch.
        $this->assertMatchesRegularExpression('#^<div class="sign-line"><p class="line"><span>توقيع الموظف/</span><span class="fill">&\#8203;<span>\.{5}</span>\.+</span></p>'
            .'<span class="date">التاريخ/ <span class="dl" style="letter-spacing: 1.38pt">\.+</span> / <span class="dl" style="letter-spacing: 1.38pt">\.+</span> / 20م</span></div>$#u', $html);
    }

    /** Each paper prints a signed line's image exactly on the lines it can be signed on (design 2026-12-14-system-signing). */
    public function test_each_paper_stamps_only_its_sign_lines(): void
    {
        foreach (PdfType::cases() as $type) {
            $source = (string) file_get_contents(dirname(__DIR__, 2).'/resources/views/pdf/'.str_replace('_', '-', $type->value).'.blade.php');
            foreach (['manager', 'hr', 'ceo'] as $line) {
                $this->assertSame(in_array($line, $type->signLines(), true), str_contains($source, "\$stamps['{$line}']"), "{$type->value} {$line}");
            }
        }
    }

    public function test_a_signature_under_a_heading_stands_on_the_headings_side(): void
    {
        // «مدير الشركة» is on the left of its paper, so the image under it is too.
        $page = (string) file_get_contents(resource_path('views/pdf/page.blade.php'));
        $this->assertStringContainsString('.stamp-under { display: block; height: 40pt; max-width: 170pt; margin: 4pt auto 0 0;', $page);
        // The job offer fills its page: its signature stands beside the heading, never under it on a second page.
        $offer = (string) file_get_contents(resource_path('views/pdf/job-offer-letter.blade.php'));
        $this->assertStringNotContainsString('stamp-under', $offer);
        $this->assertStringContainsString('</span><img class="stamp" src="{{ $stamps[\'hr\'] }}"', $offer);
    }

    public function test_a_stamped_line_prints_the_image_in_place_of_its_leader(): void
    {
        $html = Blade::render('<x-pdf.line label="توقيع المالية/" hand stamp="data:image/png;base64,AA==" />');
        $this->assertSame('<p class="line"><span>توقيع المالية/</span><img class="stamp" src="data:image/png;base64,AA==" alt="توقيع المالية/"></p>', $html);
        $html = Blade::render('<x-pdf.sign-line label="مدير الشركة/" stamp="data:image/png;base64,AA==" />');
        // the line drops its leader for the image; the hand date run beside it stays
        $this->assertStringContainsString('<p class="line"><span>مدير الشركة/</span><img class="stamp" src="data:image/png;base64,AA==" alt="مدير الشركة/"></p><span class="date">', $html);
    }

    public function test_a_pair_always_carries_the_gutter(): void
    {
        foreach (['', '<bdi>X</bdi>'] as $right) {
            $html = Blade::render('<x-pdf.pair :split="327.1"><x-slot:right>'.$right.'</x-slot:right><x-slot:left>Y</x-slot:left></x-pdf.pair>');
            $this->assertMatchesRegularExpression('#grid-template-columns: 327.1pt 1fr"><p style="padding-left: 7pt">'.preg_quote($right, '#').'</p><p>Y</p>#u', $html);
        }
    }

    public function test_a_choice_renders_marked_and_unmarked_circles(): void
    {
        $choice = fn (string $marked): string => Blade::render('<x-pdf.choice :width="118.32" :circle="[29, 26.2]" :gap="23.7" '.$marked.'>- عارضة</x-pdf.choice>');

        $this->assertStringContainsString('- عارضة <span class="circle marked" style="width: 29pt; height: 26.2pt; margin-inline-start: 23.7pt"></span>', $choice(':marked="true"'));
        $this->assertStringContainsString('- عارضة <span class="circle" style="width: 29pt; height: 26.2pt; margin-inline-start: 23.7pt"></span>', $choice(''));
    }
}
