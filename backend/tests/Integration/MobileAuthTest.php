<?php
declare(strict_types=1);

use app\auth\Support\Clock;
use app\mobile\Controller\MemberController;
use app\mobile\Service\MemberAuth;
use app\mobile\Service\WechatClient;
use app\support\ApiException;
use app\system\Repository\MemberRepository;
use PHPUnit\Framework\Attributes\CoversNothing;
use think\facade\Config;

#[CoversNothing]
final class MobileAuthTest extends BaseTestCase
{
    private MemberAuth $auth;
    private WechatClient $wechat;
    private Clock $clock;
    private string $openid;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set(['app_id' => 'unit-app', 'secret' => 'unit-secret'], 'wechat');
        $this->openid = 'tu_wx_' . bin2hex(random_bytes(12));
        $this->wechat = new class extends WechatClient {
            public array $result;
            protected function exchange(string $query): array
            {
                parse_str($query, $params);
                if ($params !== ['appid' => 'unit-app', 'secret' => 'unit-secret', 'js_code' => 'testCode', 'grant_type' => 'authorization_code']) {
                    throw new RuntimeException('invalid exchange');
                }
                return $this->result;
            }
        };
        $this->wechat->result = ['openid' => $this->openid, 'session_key' => 'private-key'];
        $this->clock = new class extends Clock {
            public int $time = 100000;
            public function now(): int { return $this->time; }
        };
        $this->auth = new MemberAuth($this->wechat, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->pdo->prepare('DELETE FROM wechat_member WHERE openid IN (?,?)')->execute([$this->openid, $this->openid . '_next']);
        Config::set(['app_id' => '', 'secret' => ''], 'wechat');
        parent::tearDown();
    }

    private function rejects(int $status, callable $action): void
    {
        try {
            $action();
            $this->fail('request should fail');
        } catch (ApiException $e) {
            $this->assertSame($status, $e->getHttpStatus());
        }
    }

    public function testRegisterLoginRotateAndLogout(): void
    {
        $first = $this->auth->login('testCode');
        $this->assertTrue($first['isNewUser']);
        $this->assertStringNotContainsString('private-key', json_encode($first));
        $this->assertStringNotContainsString($this->openid, json_encode($first));
        $this->auth->updateProfile($first['accessToken'], '新昵称');
        $login = $this->auth->login('testCode');
        $this->assertFalse($login['isNewUser']);
        $this->assertSame($first['userId'], $login['userId']);
        $this->assertSame('新昵称', $login['user']['nickname']);
        $new = $this->auth->refresh($login['refreshToken']);
        $this->assertNotSame($login['refreshToken'], $new['refreshToken']);
        $this->rejects(401, fn () => $this->auth->refresh($login['refreshToken']));
        $this->rejects(401, fn () => $this->auth->profile($login['accessToken']));
        $this->rejects(401, fn () => $this->auth->profile($new['refreshToken']));
        $this->auth->logout($new['accessToken']);
        $this->rejects(401, fn () => $this->auth->refresh($new['refreshToken']));
        $this->rejects(401, fn () => $this->auth->profile($new['accessToken']));
        $this->assertSame($first['userId'], $this->auth->profile($first['accessToken'])['id']);
    }

    public function testExistingMemberDisableRelinkAndDelete(): void
    {
        $repo = new MemberRepository();
        $id = $repo->insert(['nickname' => '已有会员', 'openid' => $this->openid, 'mobile' => '13998761235', 'remark' => '内部备注']);
        $first = $this->auth->login('testCode');
        $this->assertSame((string) $id, $first['userId']);
        $this->assertSame('139****1235', $first['user']['mobile']);
        $this->assertArrayNotHasKey('remark', $first['user']);
        $repo->update($id, ['status' => 0]);
        $this->rejects(403, fn () => $this->auth->login('testCode'));
        $repo->update($id, ['status' => 1]);
        $this->rejects(401, fn () => $this->auth->profile($first['accessToken']));
        $second = $this->auth->login('testCode');
        $repo->update($id, ['openid' => $this->openid . '_next']);
        $this->rejects(401, fn () => $this->auth->refresh($second['refreshToken']));
        $this->wechat->result['openid'] .= '_next';
        $third = $this->auth->login('testCode');
        $repo->delete($id);
        $this->rejects(401, fn () => $this->auth->profile($third['accessToken']));
        $this->rejects(401, fn () => $this->auth->refresh($third['refreshToken']));
    }

    public function testProfileOnboardingWithOptionalMobile(): void
    {
        $login = $this->auth->login('testCode');
        $token = $login['accessToken'];
        $this->assertTrue($login['user']['needsProfile']);
        $this->assertSame('', $login['user']['avatar']);
        $this->rejects(401, fn () => $this->auth->updateProfile('', '小云', '13998761234'));
        foreach (['123', '139****1234', '12012345678', ['13998761234']] as $invalid) {
            $this->rejects(422, fn () => $this->auth->updateProfile($token, '无效资料', $invalid));
        }
        $this->assertSame('', $this->auth->updateProfile($token, '微信会员', '')['mobile']);
        $path = tempnam(sys_get_temp_dir(), 'avatar');
        try {
            file_put_contents($path, 'invalid');
            $file = new \think\file\UploadedFile($path, 'avatar.png', 'image/png', 0, true);
            $this->rejects(422, fn () => $this->auth->updateWithAvatar($token, '无效资料', $file, '13998761234'));
            $this->assertSame($login['user'], $this->auth->profile($token));
            imagepng(imagecreatetruecolor(48, 60), $path);
            $profile = $this->auth->updateWithAvatar($token, '小云', $file, '13998761234');
            $this->assertSame('139****1234', $profile['mobile']);
            $this->assertSame($profile, $this->auth->updateProfile($token, '小云'));
            $this->assertSame($profile, $this->auth->updateProfile($token, '小云', ''));
            $this->assertStringStartsWith('data:image/jpeg;base64,', $profile['avatar']);
            $this->assertFalse($profile['needsProfile']);
            $this->assertSame($profile, $this->auth->login('testCode')['user']);
        } finally {
            unlink($path);
        }
        $this->wechat->result['openid'] .= '_next';
        $other = $this->auth->login('testCode')['accessToken'];
        $before = $this->auth->updateProfile($other, '原昵称', '13800000001');
        $this->rejects(409, fn () => $this->auth->updateProfile($other, '新昵称', '13998761234'));
        $this->assertSame($before, $this->auth->profile($other));
    }

    public function testProfileEndpointsSaveMobileForCurrentMemberOnly(): void
    {
        $login = $this->auth->login('testCode');
        $controller = new MemberController($this->auth);
        $request = new class extends \app\Request {
            public $upload;
            public function file(string $name = '')
            {
                return $name === 'avatar' ? $this->upload : null;
            }
        };
        $request->withHeader(['authorization' => 'Bearer ' . $login['accessToken'], 'content-type' => 'application/json']);
        $request->withInput(json_encode(['nickname' => '初始昵称', 'mobile' => '13998761234', 'id' => '99999']));
        $saved = $controller->update($request)->getData()['data'];
        $this->assertSame('139****1234', $saved['mobile']);
        $this->assertSame($login['userId'], $saved['id']);
        $request->withPost(['nickname' => '微信昵称', 'avatar' => 'wxfile://temp', 'mobile' => '13912345678']);
        $this->rejects(422, fn () => $controller->uploadProfile($request));
        $path = tempnam(sys_get_temp_dir(), 'avatar');
        try {
            imagejpeg(imagecreatetruecolor(32, 40), $path);
            $request->upload = new \think\file\UploadedFile($path, 'photo.jpg', 'image/jpeg', 0, true);
            $profile = $controller->uploadProfile($request)->getData()['data'];
            $this->assertSame('微信昵称', $profile['nickname']);
            $this->assertSame('139****5678', $profile['mobile']);
            $this->assertFalse($profile['needsProfile']);
            $this->assertStringStartsWith('data:image/jpeg;base64,', $profile['avatar']);
        } finally {
            unlink($path);
        }
    }

    public function testExpiryAndExchangeFailures(): void
    {
        $login = $this->auth->login('testCode');
        $this->clock->time += $login['expiresIn'];
        $this->rejects(401, fn () => $this->auth->profile($login['accessToken']));
        $this->clock->time = 100000 + $login['refreshExpiresIn'];
        $this->rejects(401, fn () => $this->auth->refresh($login['refreshToken']));
        $this->rejects(422, fn () => $this->auth->login(['openid' => $this->openid]));
        $this->wechat->result = ['errcode' => 40029];
        $this->rejects(401, fn () => $this->auth->login('testCode'));
        $this->wechat->result = ['errcode' => 40125];
        $this->rejects(503, fn () => $this->auth->login('testCode'));
        $this->wechat->result = [];
        $this->rejects(502, fn () => $this->auth->login('testCode'));
        Config::set(['app_id' => '', 'secret' => ''], 'wechat');
        $this->rejects(503, fn () => $this->auth->login('testCode'));
    }
}
