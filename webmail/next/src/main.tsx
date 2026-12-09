// SPDX-License-Identifier: GPL-3.0-or-later
import { render } from 'preact';
import { App } from './app';
import { registerSW } from './push';
import './styles/tokens.css';
import './styles/app.css';

render(<App />, document.getElementById('app')!);
registerSW();
