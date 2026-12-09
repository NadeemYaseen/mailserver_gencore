# included by gencore-autoconfig.tmpl
proxy_pass http://__WEBMAIL_UPSTREAM__;
proxy_http_version 1.1;
proxy_set_header Host $host;
proxy_set_header X-Real-IP $remote_addr;
proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
client_max_body_size 64k;
add_header X-Content-Type-Options "nosniff" always;
