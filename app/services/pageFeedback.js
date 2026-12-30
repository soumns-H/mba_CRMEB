// 每个页面实例独立计数，上一页的慢请求不能控制当前页的浮层。
const scopes = new WeakMap();
function currentScope() {
  const stack = getCurrentPages();
  const page = stack[stack.length - 1];
  if (!page) return null;
  if (!scopes.has(page)) scopes.set(page, { pending: 0, listener: null });
  return scopes.get(page);
}

export function observeRequests(listener) {
  const scope = currentScope();
  if (!scope) return () => {};
  scope.listener = listener;
  listener(scope.pending > 0);
  return () => {
    if (scope.listener === listener) scope.listener = null;
  };
}

export function trackRequest(promise) {
  const scope = currentScope();
  if (!scope) return promise;
  if (++scope.pending === 1) scope.listener?.(true);
  return promise.finally(() => {
    if (--scope.pending === 0) scope.listener?.(false);
  });
}

// 快请求不显示，连续请求合并。只延长提示的可见时间，不推迟数据更新。
export function delayedIndicator(render) {
  let timer, shownAt, active = false;
  return {
    update(next) {
      if (active === next) return;
      active = next;
      clearTimeout(timer);
      if (active && shownAt === undefined) {
        timer = setTimeout(() => {
          shownAt = Date.now();
          render(true);
        }, 280);
      } else if (!active && shownAt !== undefined) {
        timer = setTimeout(() => {
          shownAt = undefined;
          render(false);
        }, Math.max(0, 260 - (Date.now() - shownAt)));
      }
    },
    stop() { clearTimeout(timer); }
  };
}

// 底部四个原生标签页会复用页面实例，只有跨标签时播放方向过渡。
let lastTab;
export function tabMotion(index) {
  const previous = lastTab;
  lastTab = index;
  if (previous === undefined || previous === index) return '';
  return index > previous ? 'enter-right' : 'enter-left';
}

// 首次打开时先排好内容，等页面可见后再播放完整的滑入动画。
// 后续切换直接复用已就绪的页面，不再等待首帧。
export function startTabMotion() {
  // #ifdef H5
  if (this.motion && typeof requestAnimationFrame === 'function') {
    let frames = 4;
    const afterPaint = () => {
      if (--frames > 0) requestAnimationFrame(afterPaint);
      else this.motionReady = true;
    };
    requestAnimationFrame(afterPaint);
    return;
  }
  // #endif
  this.motionReady = true;
}
