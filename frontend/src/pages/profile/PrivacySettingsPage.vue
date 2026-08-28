<template>
  <q-page padding>
    <div class="row items-center q-mb-lg">
      <q-btn flat round icon="arrow_back" color="grey-7" @click="$router.push('/profile')" />
      <h1 class="page-title page-title--sm q-ml-sm">Privacy Settings</h1>
    </div>

    <!-- DM Privacy -->
    <q-card flat bordered class="q-mb-lg">
      <q-card-section>
        <div class="text-subtitle1 text-weight-bold q-mb-xs">Who can message you?</div>
        <div class="text-caption text-grey-6 q-mb-md">
          Control who can start a direct conversation with you.
        </div>

        <q-option-group
          v-model="dmPrivacy"
          :options="dmOptions"
          color="deep-purple"
        />

        <q-btn
          unelevated
          color="deep-purple"
          label="Save"
          class="q-mt-md"
          :loading="saving"
          @click="saveDmPrivacy"
        />
      </q-card-section>
    </q-card>

    <!-- Push notifications on this device -->
    <q-card v-if="push.supported" flat bordered class="q-mb-lg">
      <q-card-section>
        <div class="text-subtitle1 text-weight-bold q-mb-xs">Notifications on this device</div>
        <div class="text-caption text-grey-6 q-mb-md">
          Get a nudge when someone messages you, joins your trip or approves a booking —
          even when Mera Musafir isn't open.
        </div>

        <div v-if="push.denied" class="push-note">
          <q-icon name="notifications_off" size="18px" />
          <div>
            <strong>Blocked in your browser</strong>
            <span>
              You turned notifications off for this site. Re-allow them in your browser's
              site settings, then come back.
            </span>
          </div>
        </div>

        <div v-else-if="!push.serverReady" class="push-note">
          <q-icon name="info" size="18px" />
          <div>
            <strong>Not set up yet</strong>
            <span>Push notifications aren't configured on the server.</span>
          </div>
        </div>

        <q-toggle
          v-else
          :model-value="push.enabled"
          :disable="push.busy"
          color="deep-purple"
          size="lg"
          :label="push.enabled ? 'On for this device' : 'Off'"
          @update:model-value="togglePush"
        />
      </q-card-section>
    </q-card>

    <!-- Blocked Users -->
    <q-card flat bordered class="q-mb-lg">
      <q-card-section>
        <div class="text-subtitle1 text-weight-bold q-mb-xs">Blocked Users</div>
        <div class="text-caption text-grey-6 q-mb-md">
          Blocked users cannot see your trips and their messages are hidden from you.
        </div>

        <div v-if="safetyStore.loading" class="q-py-md">
          <q-skeleton v-for="n in 3" :key="n" type="rect" height="56px" class="q-mb-sm" />
        </div>

        <div v-else-if="safetyStore.blockedUsers.length === 0" class="text-center q-py-xl text-grey-5">
          <q-icon name="people_outline" size="3em" />
          <div class="text-body2 q-mt-sm">You haven't blocked anyone</div>
        </div>

        <q-list v-else separator>
          <q-item v-for="user in safetyStore.blockedUsers" :key="user.id">
            <q-item-section avatar>
              <q-avatar size="40px" color="grey-3" text-color="grey-8">
                <img v-if="user.avatar" :src="user.avatar" />
                <span v-else class="text-weight-bold">{{ user.name?.[0]?.toUpperCase() }}</span>
              </q-avatar>
            </q-item-section>
            <q-item-section>
              <q-item-label>{{ user.name }}</q-item-label>
            </q-item-section>
            <q-item-section side>
              <q-btn
                outline
                color="primary"
                label="Unblock"
                size="sm"
                :loading="unblocking === user.id"
                @click="unblock(user)"
              />
            </q-item-section>
          </q-item>
        </q-list>
      </q-card-section>
    </q-card>
  </q-page>
</template>

<script setup>
import { reactive, ref, onMounted } from 'vue'
import { useQuasar } from 'quasar'
import { useAuthStore } from 'src/stores/authStore'
import { useSafetyStore } from 'src/stores/safetyStore'
import {
  currentSubscription,
  disablePush,
  enablePush,
  fetchPushConfig,
  isPushSupported,
  permissionState,
} from 'src/utils/push'

const $q = useQuasar()
const authStore = useAuthStore()
const safetyStore = useSafetyStore()

const dmPrivacy = ref('everyone')
const saving = ref(false)
const unblocking = ref(null)

const dmOptions = [
  { label: 'Everyone', value: 'everyone' },
  { label: 'People I follow', value: 'followers' },
  { label: 'Nobody', value: 'nobody' },
]

// Push state for *this* device — a person may want notifications on their
// phone but not on a shared desktop, so it's per-device, not per-account.
const push = reactive({
  supported: isPushSupported(),
  serverReady: false,
  enabled: false,
  denied: permissionState() === 'denied',
  busy: false,
})

onMounted(async () => {
  safetyStore.fetchBlockList()
  dmPrivacy.value = authStore.user?.dm_privacy ?? 'everyone'

  if (!push.supported) return

  const config = await fetchPushConfig()
  push.serverReady = !!config.enabled
  push.enabled = !!(await currentSubscription())
})

const togglePush = async (wanted) => {
  push.busy = true
  try {
    const ok = wanted ? await enablePush() : await disablePush()

    if (wanted && !ok) {
      push.denied = permissionState() === 'denied'
      $q.notify({
        color: 'negative',
        icon: 'notifications_off',
        message: push.denied
          ? 'Your browser is blocking notifications for this site.'
          : "Couldn't turn on notifications on this device.",
        position: 'top',
      })
      return
    }

    push.enabled = wanted
    $q.notify({
      color: 'positive',
      icon: wanted ? 'notifications_active' : 'notifications_off',
      message: wanted
        ? "You'll get notifications on this device."
        : 'Notifications are off for this device.',
      position: 'top',
    })
  } finally {
    push.busy = false
  }
}

const saveDmPrivacy = async () => {
  saving.value = true
  try {
    await authStore.updateProfile({
      name: authStore.user.name,
      dm_privacy: dmPrivacy.value,
    })
    $q.notify({ type: 'positive', message: 'Privacy settings saved', position: 'top' })
  } catch {
    $q.notify({ type: 'negative', message: 'Failed to save', position: 'top' })
  } finally {
    saving.value = false
  }
}

const unblock = async (user) => {
  unblocking.value = user.id
  try {
    await safetyStore.toggleBlock(user.id)
    $q.notify({ color: 'positive', icon: 'check_circle', message: `${user.name} unblocked` })
  } catch {
    $q.notify({ color: 'negative', message: 'Failed to unblock' })
  } finally {
    unblocking.value = null
  }
}
</script>

<style scoped>
/* Matches the status-note pattern used on the package page. */
.push-note {
  display: flex;
  gap: 10px;
  align-items: flex-start;
  padding: 12px 14px;
  border-radius: 12px;
  background: #f6f2f8;
  border: 1px solid #e7dcee;
  color: #5b4668;
}
.push-note strong {
  display: block;
  font-size: 0.9rem;
}
.push-note span {
  display: block;
  font-size: 0.8rem;
  color: #7a6885;
  margin-top: 2px;
}
</style>
