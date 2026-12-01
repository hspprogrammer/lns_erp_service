<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ErrorCode;
use App\Exceptions\BusinessException;
use App\Models\Material;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * 二维码与标签打印服务（《开发要求》6.1 / 6.2，B 组）。
 *
 * - 二维码内容只编码短码 URL：{wms.qr_base_url}/s/{shortCode}，不含业务信息；
 * - PNG 渲染：本机 PHP 未装 imagick（simple-qrcode format('png') 依赖它），
 *   有 imagick 时走 QrCode::format('png')，否则用 bacon 矩阵 + gd 自行栅格化（gd 已装）；
 * - 批量标签：dompdf 生成 40×30mm（读 config('wms.label')），每份标签一页，
 *   总数超过 label.max_batch 报 40001；中文用 storage/fonts 下的系统字体副本渲染。
 */
class QrLabelService
{
    /** 单个二维码 PNG 边长（px）。 */
    private const QR_PIXELS = 320;

    /** 标签内二维码 PNG 边长（px）。 */
    private const LABEL_QR_PIXELS = 240;

    /**
     * 单物料二维码信息（前端契约字段名已定死）：image 为裸 base64（不带 data: 前缀）。
     *
     * @return array{material_id: int, code: string, short_code: string, url: string, image: string, mime: string}
     */
    public function single(Material $material): array
    {
        $this->ensureQrCode($material);

        $url = (string) $material->qr_code_url;

        return [
            'material_id' => (int) $material->id,
            'code' => $material->code,
            'short_code' => (string) $material->qr_code,
            'url' => $url,
            'image' => base64_encode($this->png($url, self::QR_PIXELS)),
            'mime' => 'image/png',
        ];
    }

    /**
     * 批量生成 40×30mm 标签 PDF。
     *
     * @param  list<array{material_id: int, copies?: int}>  $items
     * @return array{filename: string, pdf: string}
     */
    public function batchPdf(array $items): array
    {
        $maxBatch = (int) config('wms.label.max_batch', 200);

        $total = 0;
        foreach ($items as $item) {
            $total += max(1, (int) ($item['copies'] ?? 1));
        }

        if ($total > $maxBatch) {
            throw new BusinessException(
                sprintf('一次最多生成 %d 张标签，当前需要 %d 张', $maxBatch, $total),
                ErrorCode::VALIDATION_FAILED,
            );
        }

        $materials = Material::query()
            ->whereIn('id', array_column($items, 'material_id'))
            ->get()
            ->keyBy('id');

        $width = (int) config('wms.label.width_mm', 40);
        $height = (int) config('wms.label.height_mm', 30);
        $labels = '';

        foreach ($items as $item) {
            /** @var Material|null $material */
            $material = $materials->get((int) $item['material_id']);

            if ($material === null) {
                throw new BusinessException(
                    sprintf('物料[%s]不存在', (string) $item['material_id']),
                    ErrorCode::NOT_FOUND,
                );
            }

            $this->ensureQrCode($material);
            $copies = max(1, (int) ($item['copies'] ?? 1));
            $label = $this->labelHtml($material, $width, $height);

            for ($i = 0; $i < $copies; $i++) {
                $labels .= $label;
            }
        }

        $html = $this->pageHtml($labels, $width, $height);
        $pdf = Pdf::loadHTML($html)->output();

        return [
            'filename' => sprintf('material-labels-%s.pdf', now()->format('YmdHis')),
            'pdf' => $pdf,
        ];
    }

    /**
     * 生成二维码 PNG 二进制。
     */
    public function png(string $text, int $pixels): string
    {
        if (extension_loaded('imagick')) {
            return (string) QrCode::format('png')->size($pixels)->margin(2)->generate($text);
        }

        return $this->renderPngWithGd($text, $pixels);
    }

    /**
     * 物料没有短码时补一个并落库（历史数据兜底）。
     */
    private function ensureQrCode(Material $material): void
    {
        if ($material->hasQrCode()) {
            return;
        }

        $material->assignQrCode();
        $material->save();
    }

    /**
     * gd 栅格化：bacon Encoder 生成矩阵后逐模块绘制（无 imagick 环境的 PNG 方案）。
     */
    private function renderPngWithGd(string $text, int $pixels): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
        $modules = $matrix->getWidth();
        $margin = 2;
        $total = $modules + $margin * 2;
        $scale = max(1, intdiv($pixels, $total));
        $size = $scale * $total;

        $img = imagecreatetruecolor($size, $size);
        if ($img === false) {
            throw new BusinessException('二维码图片生成失败', ErrorCode::SERVER_ERROR);
        }

        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefilledrectangle($img, 0, 0, $size, $size, (int) $white);

        for ($y = 0; $y < $modules; $y++) {
            for ($x = 0; $x < $modules; $x++) {
                if ($matrix->get($x, $y) === 1) {
                    imagefilledrectangle(
                        $img,
                        ($x + $margin) * $scale,
                        ($y + $margin) * $scale,
                        ($x + $margin + 1) * $scale - 1,
                        ($y + $margin + 1) * $scale - 1,
                        (int) $black,
                    );
                }
            }
        }

        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return $png;
    }

    /**
     * 单张标签 HTML：左二维码，右编码/名称/规格/单位（6.2）。
     */
    private function labelHtml(Material $material, int $width, int $height): string
    {
        $png = base64_encode($this->png((string) $material->qr_code_url, self::LABEL_QR_PIXELS));
        $qrSize = (int) floor($height * 0.72);

        $code = e($material->code);
        $name = e($material->name);
        $spec = e((string) ($material->spec ?? ''));
        $unit = e($material->unit);

        return <<<HTML
        <div class="label">
            <table class="layout"><tr>
                <td class="qr"><img src="data:image/png;base64,{$png}" style="width:{$qrSize}mm;height:{$qrSize}mm;"/></td>
                <td class="info">
                    <div class="code">{$code}</div>
                    <div class="name">{$name}</div>
                    <div class="spec">{$spec}</div>
                    <div class="unit">单位：{$unit}</div>
                </td>
            </tr></table>
        </div>
        HTML;
    }

    /**
     * PDF 页面骨架：@page 定义 40×30mm，每张标签独占一页。
     */
    private function pageHtml(string $labels, int $width, int $height): string
    {
        $fontFace = $this->cjkFontCss();

        return <<<HTML
        <!DOCTYPE html>
        <html><head><meta charset="utf-8"/>
        <style>
            {$fontFace}
            @page { size: {$width}mm {$height}mm; margin: 0; }
            * { margin: 0; padding: 0; box-sizing: border-box; }
            body { font-family: WMSCJK, DejaVu Sans, sans-serif; }
            .label { width: {$width}mm; height: {$height}mm; padding: 1mm; page-break-after: always; overflow: hidden; }
            table.layout { width: 100%; height: 100%; border-collapse: collapse; }
            td.qr { width: 45%; text-align: center; vertical-align: middle; }
            td.info { width: 55%; vertical-align: middle; padding-left: 1mm; }
            .code { font-size: 8pt; font-weight: bold; }
            .name { font-size: 7pt; }
            .spec { font-size: 6pt; color: #333; }
            .unit { font-size: 6pt; color: #333; margin-top: 1mm; }
        </style>
        </head><body>{$labels}</body></html>
        HTML;
    }

    /**
     * 中文字体：把系统字体复制到 storage/fonts（dompdf chroot=base_path 之内）后 @font-face 引用。
     * 找不到可用字体时返回空串（中文将退化为方块，但 PDF 仍可生成）。
     */
    private function cjkFontCss(): string
    {
        $target = storage_path('fonts/wms-cjk.ttf');

        if (! File::exists($target)) {
            $candidates = [
                'C:/Windows/Fonts/simhei.ttf',
                'C:/Windows/Fonts/Deng.ttf',
                'C:/Windows/Fonts/simkai.ttf',
                'C:/Windows/Fonts/simfang.ttf',
                'C:/Windows/Fonts/msyh.ttf',
                '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            ];

            $source = null;
            foreach ($candidates as $candidate) {
                if (File::exists($candidate)) {
                    $source = $candidate;
                    break;
                }
            }

            if ($source === null) {
                return '';
            }

            File::ensureDirectoryExists(dirname($target));

            if (! @copy($source, $target)) {
                return '';
            }
        }

        $url = str_replace('\\', '/', $target);

        return "@font-face { font-family: 'WMSCJK'; src: url('file:///{$url}') format('truetype'); }";
    }
}
