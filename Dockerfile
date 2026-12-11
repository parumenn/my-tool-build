FROM php:8.4.27-apache

# フロントエンドのビルド結果をコピー
COPY dist /var/www/html/
# PHPのバックエンドディレクトリをコピー（distに含まれていない場合）
COPY backend /var/www/html/backend/

# MYT-01/MYT-08: Apache セキュリティ設定（backend/data の配信禁止、
# セキュリティヘッダ、バージョン情報抑制）と PHP 設定を導入
COPY docker/mytool-apache.conf /etc/apache2/conf-available/mytool-security.conf
COPY docker/mytool-php.ini /usr/local/etc/php/conf.d/mytool.ini
RUN a2enmod headers && a2enconf mytool-security

# Apacheユーザー（www-data）に書き込み権限を付与
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
