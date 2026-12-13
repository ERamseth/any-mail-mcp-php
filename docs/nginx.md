# nginx

On Apache and LiteSpeed the included `.htaccess` does everything. Most Plesk and cPanel servers run nginx in front of Apache – then `.htaccess` still applies and nothing needs to be done.

Only for **nginx without Apache** (nginx + PHP-FPM), add this to the server block whose `root` is the app folder:

```nginx
# Never serve code, dependencies, data or tooling.
location ~ ^/(src|templates|vendor|data|tests|docs|bin|scripts)(/|$) { return 403; }
location ~ /\.(?!well-known/acme-challenge/) { return 403; }
location ~ \.(md|lock|json|xml|dist|sh)$ { return 403; }

# OAuth discovery documents come from the app.
location ~ ^/\.well-known/(oauth-|openid-) { rewrite ^ /index.php last; }

# Static files of the app; everything else goes to the front controller.
location / { try_files $uri /index.php$is_args$args; }

location = /index.php {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_param HTTP_AUTHORIZATION $http_authorization;
    fastcgi_pass unix:/run/php/php8.2-fpm.sock;   # adjust to your PHP-FPM
}
# No other PHP file may run.
location ~ \.php$ { return 403; }
```

Check afterwards: `https://your-host/src/App.php` and `https://your-host/vendor/autoload.php` must answer 403 or 404, and the admin area shows no warning about the data folder.
