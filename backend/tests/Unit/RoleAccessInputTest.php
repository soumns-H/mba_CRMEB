<?php
declare(strict_types=1);

use app\Request;
use app\support\ApiException;
use app\system\Controller\RoleController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use think\App;
use think\Container;

#[CoversNothing]
final class RoleAccessInputTest extends TestCase
{
    public function testInvalidBodiesRejectedBeforeOpeningATransaction(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/vendor/topthink/framework/src/helper.php';
        $previous = Container::getInstance();
        try {
            new App($root);
            foreach ([
                '{}',
                '{"permission_codes":[]}',
                '{"menu_ids":[]}',
                '{"permission_codes":null,"menu_ids":[]}',
                '{"permission_codes":[],"menu_ids":{}}',
                '{"permission_codes":{"0":"sys.user.read"},"menu_ids":[]}',
                '{"permission_codes":[],"menu_ids":[],"menu_ids":[]}',
                '{"permission_codes":[],"menu_ids":[],"status":1}',
                '{"permission_codes":[1],"menu_ids":[]}',
                '{"permission_codes":["wrong"],"menu_ids":[]}',
                '{"permission_codes":[],"menu_ids":[1]}',
                '{"permission_codes":[],"menu_ids":["01"]}',
                '{"permission_codes":[],"menu_ids":["999999999999999999999"]}',
            ] as $raw) {
                $request = (new Request())->withHeader(['Content-Type' => 'application/json'])->withInput($raw);
                $request->sessionContext = (object) ['userId' => 1];
                $request->requestId = 'role-bad';
                try {
                    (new RoleController())->access($request, '1');
                    $this->fail('无效请求必须返回 422：' . $raw);
                } catch (ApiException $e) {
                    $this->assertSame(422, $e->getHttpStatus(), $raw);
                }
            }
        } finally {
            Container::setInstance($previous);
        }
    }
}
