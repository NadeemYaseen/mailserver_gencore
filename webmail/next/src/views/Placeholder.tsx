// SPDX-License-Identifier: GPL-3.0-or-later
import { Icon } from '../icons';

/** Screen not built yet in the new app: link to the same screen in the current app. */
export function Placeholder({ title, icon }: { title: string; icon: string }) {
  return (
    <main id="main" class="main placeholder">
      <div class="empty">
        <Icon name={icon} size={40} />
        <h2>{title}</h2>
        <p class="muted">This part of the new app is still being built. Use it in the <a href="/app/">current app</a> for now.</p>
      </div>
    </main>
  );
}
