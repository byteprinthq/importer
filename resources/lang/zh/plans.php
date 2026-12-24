<?php

return [
    'sources' => '来源',
    'sources_help' => '文件可以从哪里导入。对整个面板关闭的来源保持关闭。',
    'sources.panel' => '其他面板',
    'sources.sftp' => 'SFTP',
    'sources.ftp' => 'FTP',
    'sources.archive' => '链接中的压缩包',
    'sources.git' => 'Git 仓库',
    'size' => '单次导入上限',
    'size_help' => '一次导入最多可带入多少。0：套餐不设限制。压缩包和 git 的大小只有下载时才知道：超限即停止，已下载的内容保留。',
    'daily' => '每天导入次数',
    'daily_help' => '每台服务器 24 小时内可发起的导入次数。0：不限。仅比较不计数，继续已计数的导入也不计数。',
    'closing.stays' => '正在进行的导入会完成。已保存的位置和列表保留，但不能开始新的导入。',
];
