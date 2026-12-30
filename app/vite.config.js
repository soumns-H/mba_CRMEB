import { defineConfig } from 'vite';
import uni from '@dcloudio/vite-plugin-uni';

/** 本文件仅用于 uni-app CLI 编译微信小程序（HBuilderX 运行时使用内置编译器）。 */
export default defineConfig({
  plugins: [uni()]
});
