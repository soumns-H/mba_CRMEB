<?php
declare(strict_types=1);

namespace app\mobile\Service;

use app\support\ApiException;
use think\file\UploadedFile;

final class MemberAvatar
{
    private const SIZE = 160;

    public static function thumbnail(mixed $file): string
    {
        if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > 2097152) {
            throw new ApiException('AVATAR_INVALID', '请上传不超过 2 MB 的头像', 422);
        }
        $path = $file->getPathname();
        $info = @getimagesize($path);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || min($info[0], $info[1]) < 1 || max($info[0], $info[1]) > 4096 || $info[0] * $info[1] > 12000000) {
            throw new ApiException('AVATAR_INVALID', '请选择尺寸合适的 JPG、PNG 或 WebP 图片', 422);
        }
        if (!extension_loaded('gd')) {
            throw new ApiException('AVATAR_UNAVAILABLE', '服务器未启用图片处理服务', 503);
        }
        $source = @imagecreatefromstring(file_get_contents($path));
        if (!$source) {
            throw new ApiException('AVATAR_INVALID', '头像图片无法读取', 422);
        }
        // 只保存居中裁剪、重新编码的缩略图，不保留原图及其元数据。
        $size = self::SIZE;
        $side = min($info[0], $info[1]);
        $thumb = imagecreatetruecolor($size, $size);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $source, 0, 0, intdiv($info[0] - $side, 2), intdiv($info[1] - $side, 2),
            $size, $size, $side, $side);
        ob_start();
        try {
            imagejpeg($thumb, null, 84);
            $data = 'data:image/jpeg;base64,' . base64_encode(ob_get_contents());
        } finally {
            ob_end_clean();
        }
        if (strlen($data) > 65535 || strlen($data) < 24) {
            throw new ApiException('AVATAR_INVALID', '头像处理失败，请更换图片', 422);
        }
        return $data;
    }
}
