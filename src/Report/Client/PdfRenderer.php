<?php

declare(strict_types=1);

namespace LaravelUpgrader\Report\Client;

use Dompdf\Dompdf;
use Dompdf\Options;

final class PdfRenderer
{
    public function render(string $html, string $footerText): string
    {
        $options = new Options();
        // The report embeds everything it needs (logo as a data URI): no remote fetches.
        $options->setIsRemoteEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot([sys_get_temp_dir()]);
        // Dompdf's own folder is read-only inside the .phar and in global installs: its font cache goes to temp.
        $cache = sys_get_temp_dir() . '/laravel-upgrader-dompdf';
        @mkdir($cache, 0700, true);
        $options->setFontCache($cache);
        $options->setTempDir($cache);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 140, $canvas->get_height() - 36, $footerText, $font, 7.5, [0.45, 0.5, 0.58]);

        return (string) $dompdf->output();
    }
}
