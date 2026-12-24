import axios from 'axios';

if (typeof window !== "undefined") {
    window.axios = axios;
    window.axios.defaults.headers.common["X-Requested-With"] = "XMLHttpRequest";
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
    if (csrfToken) {
        axios.defaults.headers.common["X-CSRF-TOKEN"] = csrfToken;
    }
}
