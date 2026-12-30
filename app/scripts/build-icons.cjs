// Reuse the admin Lucide set. Native WeChat tabs require local raster icons.
const path = require('node:path');
const fs = require('node:fs');
const fromAdmin = require('node:module').createRequire(path.resolve(__dirname, '../../frontend/package.json'));
const { chromium } = fromAdmin('playwright');
const { renderToStaticMarkup } = fromAdmin('react-dom/server');
const { createElement } = fromAdmin('react');
const icons = fromAdmin('lucide-react');
const root = path.resolve(__dirname, '../static');
const names = {
  parking: 'CarFront', 'parking-coupon': 'ParkingSquare', points: 'Coins', mall: 'ShoppingBag',
  coupon: 'Ticket', 'coupon-check': 'TicketCheck', 'coupon-idle': 'Clock3', gift: 'Gift',
  membership: 'Crown', receipt: 'ReceiptText', invoice: 'FileText', activity: 'CalendarDays',
  settings: 'Settings', service: 'Headset', search: 'Search', bell: 'Bell', edit: 'PenLine',
  signin: 'CalendarCheck', member: 'ContactRound', exchange: 'PackageCheck', back: 'ChevronLeft',
  down: 'ChevronDown', close: 'X', plus: 'Plus', minus: 'Minus', check: 'Check',
};
(async () => {
  const browser = await chromium.launch({ channel: 'chrome' });
  try {
    const page = await browser.newPage();
    async function draw(file, name, color, weight = 1.8) {
      if (!icons[name]) throw Error(name);
      const svg = renderToStaticMarkup(createElement(icons[name], { size: 96, color, strokeWidth: weight }));
      const png = await page.evaluate(async data => {
        const img = new Image();
        img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(data);
        await img.decode();
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 96;
        canvas.getContext('2d').drawImage(img, 0, 0);
        return canvas.toDataURL().split(',')[1];
      }, svg);
      fs.writeFileSync(path.join(root, file + '.png'), Buffer.from(png, 'base64'));
    }
    fs.mkdirSync(path.join(root, 'icons'), { recursive: true });
    for (const [key, icon] of Object.entries(names)) {
      await draw('icons/' + key, icon, ['back', 'close'].includes(key) ? '#655545' : '#98683b');
    }
    await draw('icons/check-light', 'Check', '#ffffff', 2.4);
    await draw('icons/chat-light', 'MessagesSquare', '#ffffff');
    for (const [key, icon] of Object.entries({ home: 'House', parking: 'CarFront', coupon: 'Ticket', mine: 'UserRound' })) {
      await draw('tab/' + key, icon, '#8e8276');
      await draw('tab/' + key + '-active', icon, '#a76e39', 2.2);
    }
    fs.copyFileSync(path.join(path.dirname(fromAdmin.resolve('lucide-react/package.json')), 'LICENSE'), path.join(root, 'icons/LICENSE.txt'));
  } finally {
    await browser.close();
  }
})();
