# 更新站

面板的更新源。**默认由 GitHub Actions 自动构建并托管在 GitHub Pages 上**，也可以手动发布到任何静态主机。

```
updates-site/
├── publish.php     生成器：把包 + 清单 + 页面一起产出
├── .gitignore      产物不入库（由 CI 生成）
└── releases/       发布包 zip 放这里（CI 生成）
```

产物：

| 文件 | 用途 |
| --- | --- |
| `api/latest.json` | **面板轮询的就是这个** |
| `index.html` | 人看的更新站页面 |
| `releases/aero-panel-<版本>.zip` | 发布包本体 |
| `releases.json` | 所有版本的数据（页面和清单都从它生成） |

站点是**纯静态**的：`publish.php` 一次把东西生成完，运行时不需要 PHP，也就没有动态接口可供攻击。

---

## 一、自动发版（推荐）

推一个 `v` 开头的 tag，GitHub Actions 会：跑测试 → 打发布包 → 生成更新站 → 部署 Pages → 附一份到 Release。

```bash
git tag v1.0.1
git push origin v1.0.1
```

版本号从 tag 取（`v1.0.1` → `1.0.1`），由工作流写进仓库根的 `VERSION` 文件，
所以**包里的版本号和更新站发布的清单永远是同一个数字**，不会出现「面板说自己 1.0.0、清单说 1.0.1」。

### 第一次要做的两件事

1. **开启 Pages**：仓库 → Settings → Pages → Source 选 **GitHub Actions**
   （"Deploy from a branch" 不行，工作流用的是 Pages artifact）
2. **给 Actions 写权限**：Settings → Actions → General → Workflow permissions →
   选 **Read and write permissions**（发 Release 需要）

发布完成后，面板后台「系统更新」里填：

```
https://xgp2012.github.io/areo/api/latest.json
```

部署 job 的 Summary 里也会把这个地址打出来。

### 更新说明从哪来

工作流自动取「上一个 tag 到本次 tag」之间的提交标题，写成 `- 提交标题` 的列表。
想写得更像人话，就整理好提交历史再打 tag。

---

## 二、手动发布（自建主机 / 不用 Actions）

```bash
cd D:\TZZ\sspanel
php artisan panel:package --with-vendor

cd updates-site
php publish.php \
  --file=../release/aero-panel-1.0.1.zip \
  --version=1.0.1 \
  --notes-file=说明.txt \
  --base-url=https://updates.example.com
```

然后把整个 `updates-site/`（含 `releases/`、`api/`、`index.html`）传上去。**不需要 PHP 运行环境**。

> Windows 下中文更新说明别直接写 `--notes`：控制台是 GBK，会变成乱码写进清单。
> 写进一个 UTF-8 文件用 `--notes-file=` 传，脚本会校验编码并拒绝坏字节。

自建 Apache 主机可以带上 `.htaccess`（挡掉 `site.json` / `releases.json`）。GitHub Pages 会忽略它。

---

## 清单格式

```json
{
  "version": "1.0.1",
  "released_at": "2026-12-05T10:00:00+08:00",
  "notes": "修复：……",
  "download_url": "https://xgp2012.github.io/areo/releases/aero-panel-1.0.1.zip",
  "sha256": "…",
  "min_php": "8.3",
  "panel": "Aero Panel"
}
```

面板拿到后：比版本 → 比 `min_php`（本机 PHP 太旧就**在下载前**停）→ 下载 → 校验 `sha256`
→ 备份 → 覆盖 → 迁移。任何一步不符都会中止，不会留下半个新版本。
