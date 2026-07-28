import { boot } from 'quasar/wrappers'
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

window.Pusher = Pusher

// In production Reverb sits behind Nginx TLS (wss on 443); locally it's plain
// ws on 8080. Driven by VITE_REVERB_SCHEME so the same code works in both.
const API_URL = import.meta.env.VITE_API_URL || 'http://localhost:8000'
const REVERB_TLS = ['https', 'wss'].includes(import.meta.env.VITE_REVERB_SCHEME)

export default boot(() => {
  const token = localStorage.getItem('token')

  window.Echo = new Echo({
    broadcaster:       'reverb',
    key:               import.meta.env.VITE_REVERB_APP_KEY,
    wsHost:            import.meta.env.VITE_REVERB_HOST || 'localhost',
    wsPort:            import.meta.env.VITE_REVERB_PORT || 8080,
    wssPort:           import.meta.env.VITE_REVERB_PORT || 8080,
    forceTLS:          REVERB_TLS,
    enabledTransports: ['ws', 'wss'],
    authEndpoint:      `${API_URL}/broadcasting/auth`,
    auth: {
      headers: {
        Authorization: `Bearer ${token}`,
        Accept:        'application/json',
      },
    },
  })
})
