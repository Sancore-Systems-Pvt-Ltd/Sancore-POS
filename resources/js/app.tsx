
import './bootstrap';
import { createRoot } from 'react-dom/client';
import Welcome from './components/Welcome';

const root = document.getElementById('welcome-root');

if (root) {
    createRoot(root).render(<Welcome />);
}
