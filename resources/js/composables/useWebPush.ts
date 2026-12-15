import { ref, onMounted } from 'vue'
import axios from 'axios'

function urlBase64ToUint8Array(base64String: string): Uint8Array<ArrayBuffer> {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4)
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/')
  const rawData = window.atob(base64)
  const buffer = new ArrayBuffer(rawData.length)
  const outputArray = new Uint8Array(buffer)
  for (let i = 0; i < rawData.length; ++i) {
    outputArray[i] = rawData.charCodeAt(i)
  }
  return outputArray
}

export function useWebPush(vapidPublicKey: string) {
  const isSupported = ref(false)
  const isSecure = ref(true)
  const needsIosHomeScreen = ref(false)
  const permission = ref<NotificationPermission>('default')
  const isSubscribed = ref(false)
  const loading = ref(false)
  const feedback = ref('')
  const canInstallPwa = ref(false)

  let deferredInstallPrompt: any = null

  async function refreshState() {
    if (typeof window === 'undefined') return

    isSecure.value = window.isSecureContext

    const ua = window.navigator.userAgent || ''
    const isIos = /iPad|iPhone|iPod/.test(ua)
    const isStandalone =
      (window.navigator as any).standalone === true ||
      window.matchMedia('(display-mode: standalone)').matches

    if (isIos && !isStandalone) {
      needsIosHomeScreen.value = true
    }

    isSupported.value =
      'serviceWorker' in navigator &&
      'PushManager' in window &&
      'Notification' in window

    if (!isSupported.value) return

    permission.value = Notification.permission

    try {
      const registration = await navigator.serviceWorker.ready
      const sub = await registration.pushManager.getSubscription()
      isSubscribed.value = !!sub
    } catch {
      isSubscribed.value = false
    }
  }

  onMounted(() => {
    refreshState()

    window.addEventListener('beforeinstallprompt', (e: Event) => {
      e.preventDefault()
      deferredInstallPrompt = e
      canInstallPwa.value = true
    })

    window.addEventListener('appinstalled', () => {
      deferredInstallPrompt = null
      canInstallPwa.value = false
    })
  })

  async function installPwa() {
    if (!deferredInstallPrompt) return
    deferredInstallPrompt.prompt()
    await deferredInstallPrompt.userChoice
    deferredInstallPrompt = null
    canInstallPwa.value = false
  }

  async function subscribe() {
    if (!isSupported.value || !vapidPublicKey) return
    feedback.value = ''
    loading.value = true

    try {
      const perm = await Notification.requestPermission()
      permission.value = perm

      if (perm !== 'granted') {
        feedback.value = 'Autorisation refusée dans le navigateur.'
        return
      }

      const registration = await navigator.serviceWorker.register('/sw.js')
      await navigator.serviceWorker.ready

      let sub = await registration.pushManager.getSubscription()
      if (!sub) {
        sub = await registration.pushManager.subscribe({
          userVisibleOnly: true,
          applicationServerKey: urlBase64ToUint8Array(vapidPublicKey),
        })
      }

      const json = sub.toJSON()
      const encoding =
        (PushManager as any).supportedContentEncodings?.[0] ?? 'aes128gcm'

      await axios.post('/admin/push-subscriptions', {
        endpoint: json.endpoint,
        keys: json.keys,
        content_encoding: encoding,
      })

      isSubscribed.value = true
      feedback.value = 'Notifications activées sur cet appareil !'
    } catch (e: any) {
      feedback.value =
        e?.response?.data?.message ||
        "Impossible d'activer les notifications sur cet appareil."
    } finally {
      loading.value = false
    }
  }

  async function unsubscribe() {
    if (!isSupported.value) return
    feedback.value = ''
    loading.value = true

    try {
      const registration = await navigator.serviceWorker.ready
      const sub = await registration.pushManager.getSubscription()
      if (sub) {
        await axios.delete('/admin/push-subscriptions', {
          data: { endpoint: sub.endpoint },
        })
        await sub.unsubscribe()
      }
      isSubscribed.value = false
      feedback.value = 'Notifications désactivées sur cet appareil.'
    } catch {
      feedback.value = 'Erreur lors de la désactivation.'
    } finally {
      loading.value = false
    }
  }

  async function sendTest() {
    feedback.value = ''
    loading.value = true
    try {
      const { data } = await axios.post('/admin/push-subscriptions/test')
      feedback.value = data.message || 'Test envoyé !'
    } catch (e: any) {
      feedback.value =
        e?.response?.data?.message || "Erreur lors de l'envoi du test."
    } finally {
      loading.value = false
    }
  }

  return {
    isSupported,
    isSecure,
    needsIosHomeScreen,
    permission,
    isSubscribed,
    loading,
    feedback,
    canInstallPwa,
    installPwa,
    subscribe,
    unsubscribe,
    sendTest,
  }
}
