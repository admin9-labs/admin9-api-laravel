<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $settings = [
            ['system.identity.name', '系统名称', 'string', 'system.identity', '系统对外展示名称', 10],
            ['system.identity.copyright', '版权信息', 'text', 'system.identity', '系统页脚版权信息', 20],
            ['system.identity.icp_filing_number', 'ICP备案号', 'string', 'system.identity', 'ICP备案编号', 30],
            ['system.branding.navigation_logo_url', '后台导航 Logo URL', 'string', 'system.branding', '后台导航使用的 Logo URL', 40],
            ['system.branding.login_logo_url', '登录页 Logo URL', 'string', 'system.branding', '登录页使用的 Logo URL', 50],
            ['system.branding.login_background_url', '登录页背景图 URL', 'string', 'system.branding', '登录页使用的背景图片 URL', 60],
            ['system.branding.favicon_url', '浏览器图标 URL', 'string', 'system.branding', '浏览器 Favicon URL', 70],
        ];

        $now = now();
        $rows = [];
        foreach ($settings as [$key, $name, $type, $group, $description, $sort]) {
            $rows[] = [
                'key' => $key,
                'name' => $name,
                'type' => $type,
                'config_group' => $group,
                'description' => $description,
                'sort' => $sort,
                'is_public' => true,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::connection($this->getConnection())->table('system_configs')->insertOrIgnore($rows);
    }

    /** Preserve values edited after installation. */
    public function down(): void {}
};
