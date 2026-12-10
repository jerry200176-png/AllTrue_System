const campus = { id: 1, name: '測試分校', code: 'line-test' };

export const lineStatus = {
  campus_id: campus.id,
  campus_name: campus.name,
  channel_configured: true,
  liff_configured: false,
  has_channel_token: true,
  has_channel_secret: true,
  liff_id_value: '',
  bound_count: 123,
  webhook_url: 'https://alltrue.example.test/api/v1/line/webhook/line-test-long-path-that-wraps-on-iphone-widths',
};

export async function installLineIntegrationMock(page, { savedBodies = [], notifyBodies = [], campuses = [campus] } = {}) {
  let swipe = true;
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const method = request.method();
    const { pathname } = new URL(request.url());
    if (method === 'GET') {
      if (pathname === '/api/v1/me') {
        return route.fulfill({ json: {
          id: 9001, name: 'E2E Director', role: 'director', campuses: campuses.map(item => item.id), capabilities: [],
        } });
      }
      if (pathname === '/api/v1/me/pin/status') return route.fulfill({ json: { verified: true, pin_set: true } });
      if (pathname === '/api/v1/campuses' || pathname === '/api/v1/branches') return route.fulfill({ json: campuses });
      if (pathname === '/api/v1/line/status') return route.fulfill({ json: lineStatus });
      if (pathname === '/api/v1/line/notify-settings') return route.fulfill({ json: { campus_id: 1, settings: { swipe } } });
    }
    if (method === 'POST' && pathname === '/api/v1/line/settings') {
      savedBodies.push(request.postDataJSON());
      return route.fulfill({ json: { status: { ...lineStatus, liff_configured: true, liff_id_value: '1234567890-AbCdEfGh' } } });
    }
    if (method === 'PUT' && pathname === '/api/v1/line/notify-settings') {
      const body = request.postDataJSON();
      notifyBodies.push(body);
      swipe = body.settings.swipe;
      return route.fulfill({ json: { settings: { swipe } } });
    }
    return route.fulfill({ json: { data: [] } });
  });
}
