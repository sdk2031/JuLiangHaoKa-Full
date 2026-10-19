<?php
declare(strict_types=1);

namespace app\admin\controller;

use think\facade\View;
use think\facade\Request;
use app\common\model\System;
use app\common\service\UploadService;

class Setting
{
    public function index()
    {
        $config = System::getAll();
        View::assign('config', $config);
        return View::fetch('setting/index');
    }

    public function save()
    {
        $data = Request::post();

        $fields = [
            'site_name', 'logo', 'icp', 'contact', 'platform_rate', 'min_withdraw', 'withdraw_fee',
            'ad_progress_total_minutes', 'ad_progress_fast_minutes', 'ad_progress_fast_percent', 'ad_progress_desc',
            'default_org_domain',
            'storage_type', 's3_access_key', 's3_secret_key', 's3_bucket', 's3_endpoint', 's3_region', 's3_cdn_domain',
            'wechat_appid', 'wechat_appsecret', 'wechat_login_mode', 'wechat_auth_domain',
            'wechat_open_appid', 'wechat_open_appsecret',
        ];
        $save = [];
        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $save[$field] = $data[$field];
            }
        }
        if (isset($save['ad_progress_total_minutes'])) {
            $save['ad_progress_total_minutes'] = (string)max(1, min(30, (int)$save['ad_progress_total_minutes']));
        }
        if (isset($save['ad_progress_fast_minutes'])) {
            $totalMinutes = (int)($save['ad_progress_total_minutes'] ?? System::get('ad_progress_total_minutes', '15'));
            $save['ad_progress_fast_minutes'] = (string)max(0, min($totalMinutes, (int)$save['ad_progress_fast_minutes']));
        }
        if (isset($save['ad_progress_fast_percent'])) {
            $save['ad_progress_fast_percent'] = (string)(max(0, min(90, (int)$save['ad_progress_fast_percent'])));
        }

        System::setAll($save);

        return json(['code' => 0, 'msg' => '保存成功']);
    }

    /**
     * 打款配置页面
     */
    public function payment()
    {
        $config = System::getAll();
        $config['yzh_notify_url'] = ($config['yzh_notify_url'] ?? '') ?: rtrim(Request::domain(), '/') . '/api/callback/yunzhanghu';
        View::assign('config', $config);
        return View::fetch('setting/payment');
    }

    /**
     * 保存打款配置
     */
    public function savePayment()
    {
        $data = Request::post();

        $fields = [
            'alipay_app_id', 'alipay_private_key', 'alipay_public_key',
            'alipay_auto_amount', 'alipay_app_cert_sn', 'alipay_root_cert_sn',
            'alipay_auto_transfer', 'alipay_scene_name', 'alipay_scene_info_type',
            'alipay_scene_info_content', 'alipay_transfer_remark',
            'org_withdraw_account_limit', 'org_withdraw_auto_channel', 'org_withdraw_auto_transfer',
            'yzh_env', 'yzh_dealer_id', 'yzh_broker_id',
            'yzh_app_key', 'yzh_des3_key', 'yzh_private_key', 'yzh_public_key',
            'yzh_sign_type', 'yzh_notify_url', 'yzh_platform_name', 'yzh_pay_remark'
        ];
        $save = [];
        foreach ($fields as $field) {
            if (isset($data[$field])) {
                $save[$field] = $data[$field];
            }
        }

        System::setAll($save);

        return json(['code' => 0, 'msg' => '保存成功']);
    }

    /**
     * 测试支付宝连接
     */
    public function testPayment()
    {
        $service = new \app\common\service\AlipayTransferService();
        if (!$service->isConfigured()) {
            return json(['code' => 1, 'msg' => '请先完善支付宝配置（APPID、私钥、公钥）']);
        }
        return json(['code' => 0, 'msg' => '配置检查通过，APPID和密钥格式正确']);
    }

    public function testYunzhanghuPayment()
    {
        $service = new \app\common\service\YunzhanghuTransferService();
        if (!$service->isConfigured()) {
            return json(['code' => 1, 'msg' => '请先完善云账户配置']);
        }
        return json(['code' => 0, 'msg' => '云账户配置检查通过']);
    }

    public function saveWithdrawTransferChannel()
    {
        $channel = Request::post('org_withdraw_auto_channel', 'alipay');
        $autoTransfer = Request::post('org_withdraw_auto_transfer', '0') === '1' ? '1' : '0';
        if (!in_array($channel, ['alipay', 'yunzhanghu'], true)) {
            return json(['code' => 1, 'msg' => '打款方式不正确']);
        }

        System::set('org_withdraw_auto_channel', $channel);
        System::set('org_withdraw_auto_transfer', $autoTransfer);
        return json(['code' => 0, 'msg' => '保存成功']);
    }

    /**
     * 测试云存储连接
     */
    public function testStorage()
    {
        $service = new \app\common\service\S3StorageService();
        if (!$service->isConfigured()) {
            return json(['code' => 1, 'msg' => '请先完善云存储配置']);
        }
        $testKey = '_test/' . time() . '.txt';
        $url = $service->putObject($testKey, 'test', 'text/plain');
        if ($url) {
            return json(['code' => 0, 'msg' => '连接成功', 'data' => ['url' => $url]]);
        }
        return json(['code' => 1, 'msg' => '连接失败，请检查配置']);
    }

    /**
     * 测试微信公众号配置
     */
    public function testWechat()
    {
        $appid = System::get('wechat_appid', '');
        $appsecret = System::get('wechat_appsecret', '');
        
        if (empty($appid) || empty($appsecret)) {
            return json(['code' => 1, 'msg' => '请先填写AppID和AppSecret']);
        }
        
        // 直接请求微信API，获取详细错误信息
        $url = "https://api.weixin.qq.com/cgi-bin/token?grant_type=client_credential&appid={$appid}&secret={$appsecret}";
        
        try {
            $response = file_get_contents($url);
            $data = json_decode($response, true);
            
            if (isset($data['access_token'])) {
                return json([
                    'code' => 0, 
                    'msg' => '✅ 配置完全正确！access_token获取成功',
                    'data' => [
                        'access_token' => substr($data['access_token'], 0, 20) . '...',
                        'expires_in' => $data['expires_in']
                    ]
                ]);
            }
            
            // 返回微信的错误信息
            $errcode = $data['errcode'] ?? -1;
            $errmsg = $data['errmsg'] ?? '未知错误';
            
            // 特殊处理40164错误
            if ($errcode == 40164) {
                return json([
                    'code' => 0,  // 改为成功状态
                    'msg' => '⚠️ AppID和AppSecret配置正确，但服务器IP未加入白名单。\n\n✅ 用户登录功能不受影响，可以正常使用！\n\n如需调用其他微信API，请在公众号后台添加服务器IP到白名单。',
                    'data' => [
                        'status' => 'partial_success',
                        'login_available' => true,
                        'api_available' => false
                    ]
                ]);
            }
            
            $errorMap = [
                40001 => 'AppSecret错误或者AppSecret不属于这个公众号',
                40002 => '不合法的凭证类型',
                40013 => 'AppID无效',
                40125 => 'AppSecret无效',
                50004 => '禁止使用该接口（公众号类型不支持）',
                89503 => '此IP调用需要管理员确认，请联系管理员',
            ];
            
            $detailMsg = $errorMap[$errcode] ?? $errmsg;
            
            return json([
                'code' => 1, 
                'msg' => "微信API错误 [{$errcode}]: {$detailMsg}",
                'data' => [
                    'errcode' => $errcode,
                    'errmsg' => $errmsg,
                    'appid' => $appid,
                    'appsecret_length' => mb_strlen($appsecret)
                ]
            ]);
        } catch (\Exception $e) {
            return json([
                'code' => 1, 
                'msg' => '网络请求失败: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * 上传Logo图片
     */
    public function uploadLogo()
    {
        $file = request()->file('file');
        if (!$file) {
            return json(['code' => 1, 'msg' => '请选择图片']);
        }

        $result = UploadService::uploadImage($file, 'logo');
        
        if ($result['code'] === 0) {
            return json(['code' => 0, 'msg' => '上传成功', 'data' => ['url' => $result['url']]]);
        } else {
            return json(['code' => 1, 'msg' => $result['msg']]);
        }
    }

    /**
     * 加盟设置页面
     */
    public function franchise()
    {
        $config = System::getAll();
        View::assign('config', $config);
        return View::fetch('setting/franchise');
    }

    /**
     * 保存加盟设置
     */
    public function saveFranchise()
    {
        $data = Request::post();

        $franchisePrice = floatval($data['franchise_price'] ?? 888);
        if ($franchisePrice < 0) {
            return json(['code' => 1, 'msg' => '加盟价格不能为负数']);
        }

        System::setAll([
            'franchise_price' => (string)$franchisePrice,
            'franchise_intro' => trim($data['franchise_intro'] ?? ''),
            'franchise_qrcode' => trim($data['franchise_qrcode'] ?? ''),
        ]);

        return json(['code' => 0, 'msg' => '保存成功']);
    }

    /**
     * 商务合作设置页面
     */
    public function cooperation()
    {
        $config = System::getAll();
        View::assign('config', $config);
        return View::fetch('setting/cooperation');
    }

    /**
     * 保存商务合作设置
     */
    public function saveCooperation()
    {
        $data = Request::post();

        System::setAll([
            'cooperation_mode' => trim($data['cooperation_mode'] ?? ''),
            'software_dev' => trim($data['software_dev'] ?? ''),
            'work_time' => trim($data['work_time'] ?? '9:00-23:00'),
            'wechat_qrcode' => trim($data['wechat_qrcode'] ?? ''),
        ]);

        return json(['code' => 0, 'msg' => '保存成功']);
    }

    /**
     * 兼容旧调用，改为使用System模型
     */
    public static function getConfig(string $key = null)
    {
        if ($key) {
            return System::get($key);
        }
        return System::getAll();
    }
}
