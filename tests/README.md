# تست end-to-end افزونه روی لپ‌تاپ (لپ‌تاپ = سرور دانلود)

این تست بدون هیچ سرور واقعی، کل مسیر «لینک هش‌شده → بررسی توکن → کسر سهمیه» را می‌سنجد.
سرور دانلود جعلی همان فرمول `nginx_secure_link` را چک می‌کند:
`token = base64url(md5(expires . uri . mode . ip . cookie . ' ' . secret))` و با `policy=low` مقدار ip/cookie خالی است.

## ۱) بالا آوردن سرور جعلی (کانتینر روی همان شبکه وردپرس)

```bash
mkdir -p /tmp/dl/files/movies
head -c 1048576 /dev/urandom > /tmp/dl/files/movies/test.mp4
cp router.php /tmp/dl/
docker rm -f devora-dl 2>/dev/null
docker run -d --name devora-dl --network wordpress_default \
  -v /tmp/dl:/srv -w /srv wordpress-wordpress:latest php -S 0.0.0.0:8099 router.php
docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' devora-dl   # مثلا 172.20.0.4
```

`DL_SECRET` را می‌توان با `-e DL_SECRET=...` عوض کرد (پیش‌فرض `testsecret123`).

## ۲) ثبت سرور در وردپرس

```bash
docker exec -u www-data wordpress-wordpress-1 wp eval '
Devora_Server_Manager::create_server([
  "name"=>"laptop-fake","base_url"=>"http://172.20.0.4:8099","secret_key"=>"testsecret123",
  "connection_method"=>"nginx_secure_link","server_type"=>"free","access_type"=>"both",
  "expiration_val"=>1,"expiration_unit"=>"hours","policy"=>"low","is_active"=>1,
  "created_at"=>current_time("mysql"),
]);'
```

## ۳) یوزر تست + کوکی ورود

```bash
docker exec -u www-data wordpress-wordpress-1 wp eval '
$uid = (get_user_by("login","devtest")->ID) ?: wp_create_user("devtest", wp_generate_password(20), "devtest@example.com");
global $wpdb; $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->prefix}devora_user_quotas WHERE user_id=%d",$uid));
echo "user_id=$uid\ncookie=wordpress_logged_in_".COOKIEHASH."=".wp_generate_auth_cookie($uid,time()+3600,"logged_in")."\n";'
```

## ۴) تست‌ها

```bash
CK="wordpress_logged_in_<HASH>=<VALUE>"     # از مرحله ۳
RED="http://localhost:3060/?devora_action=redirect&mode=download&target=$(printf %s 'http://172.20.0.4:8099/movies/test.mp4' | base64 -w0)&file=test.mp4"

# الف) ریدایرکت باید لینک امضاشده بدهد (302 + Location با md5/expires/type)
curl -s -o /dev/null -D - -b "$CK" "$RED" | grep -i location

# ب) دانلود واقعی: باید 200 و همان بایت‌ها باشد
curl -s -o /tmp/got.mp4 -w '%{http_code} %{size_download}\n' "<LOCATION>"

# ج) توکن دستکاری‌شده → 403
curl -s -o /dev/null -w '%{http_code}\n' "$(echo "<LOCATION>" | sed 's/md5=./md5=X/')"

# د) سهمیه: با devora_free_daily_limit=3، درخواست چهارم باید 403 «محدودیت سهمیه» بدهد
for i in 2 3 4; do curl -s -o /tmp/q$i.html -w "attempt$i=%{http_code}\n" -b "$CK" "$RED"; done

# ه) مسیر API: با سهمیه صفر باید JSON با code=devora_quota برگردد
docker exec -u www-data wordpress-wordpress-1 wp eval '
wp_set_current_user(<user_id>); do_action("wp_ajax_api_bridge_bot_generate_link");'

# و) کسر سهمیه مسیر API بعد از تولید موفق لینک
docker exec -u www-data wordpress-wordpress-1 wp eval '
do_action("api_bridge_after_link_generate", <user_id>, 10, "abcdef0123456789abcdef0123456789", "http://x/y.mp4", []);'
```

## نتیجه‌های مورد انتظار

| تست | انتظار |
|---|---|
| الف | `302` + `Location: ...test.mp4?md5=…&expires=…&type=download` |
| ب | `200 1048576` و `cmp` با فایل اصلی یکسان |
| ج | `403` (bad token) |
| د | دو تا `302` و سومی `403` با متن «محدودیت سهمیه» |
| ه | `{"success":false,"data":{"code":"devora_quota",...}}` |
| و | `used_today` یکی زیاد می‌شود و لاگ با `req_type=api` ثبت می‌شود |

## نکته‌ها

- `expires` گذشته → `410`.
- اگر سهمیه صفر است ولی می‌خواهی فقط مسیر لینک را تست کنی: `wp option update devora_free_daily_limit -1`.
- پاک‌سازی: `docker rm -f devora-dl` و حذف ردیف سرور از جدول `wp_devora_servers`.
- پچ قالب را با همان توگل تب «یکپارچه‌سازی قالب» می‌شود برگرداند (بلوک `[devora-lock]` حذف می‌شود، بقیه فایل دست‌نخورده).
