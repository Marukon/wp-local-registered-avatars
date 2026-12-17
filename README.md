# wp-local-registered-avatars

**Local Registered Avatars** 是一个专为注重性能与隐私的站点打造的 WordPress 轻量级本地头像插件：彻底断开 WordPress 对 Gravatar（及各类第三方头像 CDN）的外部网络依赖，并将头像上传、媒体库选择与本地加载能力严格限定于**已注册用户**。

---

## 核心特性

- **零 Gravatar 外部请求**
  - 拦截 `wp_resource_hints`，移除 `gravatar.com` 的 `dns-prefetch` 与 `preconnect`。
  - 接管 `pre_get_avatar_data`、`get_avatar_data`、`get_avatar_url` 与 `pre_get_avatar`，避免 WordPress 核心及主题（包括 Argon 主题的 `d=404` 文字头像探测、Gravatar CDN 替换及访客 QQ 头像请求）产生外部请求或控制台 404 报错。
- **仅限已注册用户本地加载**
  - **直接上传**：已注册用户在后台「用户 → 个人资料」支持上传本地图片（WebP / AVIF / JPG / PNG，最大 2 MB）。
  - **从媒体库选择**：具备 `upload_files` 权限的注册用户可直接点击「从媒体库选择」，在原生模态框中搜索、分页浏览并选用站点媒体库已有图片。
  - **自动裁剪与多尺寸本地存储**：服务端通过 `WP_Image_Editor` 自动居中裁剪为 `96px / 192px / 384px` 1:1 方图（优先转码为 WebP，保留透明通道并自动剥离 EXIF 隐私信息），存放在 `wp-content/uploads/local-avatars/`，不复制污染媒体库；更换头像或删除用户时自动清理旧磁盘文件。
  - **防邮箱冒充与访客隔离**：评论头像解析对 `WP_Comment` 严格校验 `$comment->user_id > 0`，不会根据访客评论填写的邮箱反查注册用户头像。未注册访客可在「设置 → 讨论」配置为“不输出头像”或“内置纯矢量中性占位图”。
  - **注册用户默认矢量兜底**：已注册但尚未设置图片的用户，服务端自动生成内联 `data:image/svg+xml` 首字母头像（或中性剪影），零网络请求、无布局抖动。
- **现代 Web 标准与零阻塞资源**
  - **前端零额外静态文件**：不引入任何外部 `.css` 或 `.js` 文件；头像 `<img>` 统一输出 `width`、`height`（防止 CLS）、`decoding="async"`、`loading="lazy"`（支持按调用方 `$args` 显式覆盖）、以及响应式 `srcset` 与 `sizes`。访客隐藏模式下仅在文章单页内联约 140 字节样式用于折叠空头像占位容器。
  - **后台零 `wp.media` 臃肿脚本**：不加载 WordPress 传统媒体弹窗（Backbone / jQuery UI 等数百 KB 资源），仅在用户资料页按需内联轻量样式与原生 `<script type="module">`，借助 `<dialog>`、`closedby="any"`（含低版本回退）与 WordPress REST API（`GET /wp/v2/media`）实现点击时再按需拉取媒体列表。

---

## 推荐仓库名

- `wp-local-registered-avatars`

---

## 目录结构

```text
local-registered-avatars/
├── local-registered-avatars.php   # 插件主程序（全部核心钩子、本地裁剪与原生资料页 UI）
├── uninstall.php                  # 卸载插件时清理配置项、用户元数据与 local-avatars 目录
├── README.md                      # 项目说明文档
└── .gitignore                     # Git 忽略规则
```

---

## 安装与使用

### 方式一：后台压缩包安装（推荐）

1. 在 WordPress 后台进入 **插件 → 安装插件 → 上传插件**。
2. 选择打包好的 `local-registered-avatars.zip` 并点击安装，随后启用插件。

### 方式二：手动安装

1. 将 `local-registered-avatars` 文件夹上传至站点的 `wp-content/plugins/` 目录。
2. 在 WordPress 后台 **插件** 页面启用 **Local Registered Avatars**。

### 基础配置

1. **确保开启头像总开关**：进入 **设置 → 讨论**，保持勾选 **显示头像**。
2. **设置访客与默认样式**：在同一页面的 **头像** 区域配置：
   - **本地头像：访客策略**：
     - `仅注册用户显示头像（未注册访客不输出头像）`（默认）
     - `访客显示内置中性矢量占位图（纯本地内联 SVG，零网络请求）`
   - **本地头像：注册用户默认样式**：
     - `本地内联 SVG 首字母头像（依据用户昵称与 ID 生成）`（默认）
     - `本地内联 SVG 中性剪影图标`
3. **设置个人头像**：登录后的注册用户进入 **用户 → 个人资料**，可在 **本地头像（仅注册用户）** 区域直接上传本地图片，或点击 **从媒体库选择**（需具备 `upload_files` 权限）挑选现有图片，确认预览后点击页面底部的 **更新个人资料** 保存。

---

## 环境要求

- WordPress `6.0+`
- PHP `7.4+`（需启用 GD 或 Imagick 扩展以执行服务端居中裁剪与 WebP 转码）

---

## 许可证

基于 [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) 协议开源。
