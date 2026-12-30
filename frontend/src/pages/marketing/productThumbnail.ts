export async function productThumbnail(file: File) {
  if (!['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 5 * 1024 * 1024) {
    throw new Error('请选择 5 MB 以内的 JPG、PNG 或 WebP 图片')
  }
  const image = await createImageBitmap(file)
  try {
    const canvas = document.createElement('canvas')
    canvas.width = 384
    canvas.height = 288
    const ctx = canvas.getContext('2d')
    if (!ctx) throw new Error('无法处理图片')
    ctx.fillStyle = '#fff'
    ctx.fillRect(0, 0, 384, 288)
    const scale = Math.max(384 / image.width, 288 / image.height)
    const w = image.width * scale
    const h = image.height * scale
    ctx.drawImage(image, (384 - w) / 2, (288 - h) / 2, w, h)
    return canvas.toDataURL('image/jpeg', 0.84)
  } finally {
    image.close()
  }
}
