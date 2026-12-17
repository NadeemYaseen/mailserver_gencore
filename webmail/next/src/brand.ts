// SPDX-License-Identifier: GPL-3.0-or-later
// The name people see: the server's /brand answer (admin panel -> Branding, else the mail domain). Until it has
// arrived, a neutral name: never our product name, which customers' users must not see.
let app = '';
const fallbackOrg = location.hostname.split('.').slice(1).join('.') || location.hostname;
export const appName = (): string => app || 'Mail';
export const orgName = (org?: string): string => org || fallbackOrg;
export const setAppName = (name?: string) => { app = name || ''; };
