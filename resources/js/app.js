import './pwa';
import './badge';
import pushDevice from './push';
import reader from './reader';
import dashboardGrid from './dashboard-grid';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('reader', reader);
    window.Alpine.data('pushDevice', pushDevice);
    window.Alpine.data('dashboardGrid', dashboardGrid);
});
