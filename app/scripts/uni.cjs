// HBuilderX 项目直接使用根目录。CLI 需要绝对路径才能正确复制 static 和分包。
const path = require('node:path')
process.env.UNI_INPUT_DIR = path.resolve(__dirname, '..')
require('@dcloudio/vite-plugin-uni/bin/uni.js')
