import { useState, useEffect } from "react"
import axios from "axios"
import { API_URL } from "@/lib/api"

export const publicMeetingApi = {
  verifyPin: async (pin: string) => {
    const res = await axios.post(`${API_URL}/public/meetings/verify-pin`, { pin })
    return res.data
  },
  activeList: async (pin: string) => {
    const res = await axios.get(`${API_URL}/public/meetings/active`, { params: { pin } })
    return res.data?.data ?? res.data
  },
  scan: async (pin: string, qrUrl: string) => {
    const res = await axios.post(`${API_URL}/public/meetings/scan`, { pin, qr_url: qrUrl })
    return res.data
  },
}

interface BeforeInstallPromptEvent extends Event {
  prompt: () => Promise<void>
  userChoice: Promise<{ outcome: "accepted" | "dismissed" }>
}

export function useInstallPrompt() {
  const [prompt, setPrompt] = useState<BeforeInstallPromptEvent | null>(null)
  const [isInstalled, setIsInstalled] = useState(() =>
    typeof window !== "undefined" ? window.matchMedia("(display-mode: standalone)").matches : false
  )

  useEffect(() => {
    if (isInstalled) return

    const handler = (e: Event) => {
      e.preventDefault()
      setPrompt(e as BeforeInstallPromptEvent)
    }

    const onInstalled = () => setIsInstalled(true)
    window.addEventListener("beforeinstallprompt", handler)
    window.addEventListener("appinstalled", onInstalled)

    return () => {
      window.removeEventListener("beforeinstallprompt", handler)
      window.removeEventListener("appinstalled", onInstalled)
    }
  }, [isInstalled])

  const install = async () => {
    if (!prompt) return
    await prompt.prompt()
    const { outcome } = await prompt.userChoice
    if (outcome === "accepted") {
      setPrompt(null)
      setIsInstalled(true)
    }
  }

  return { canInstall: !!prompt && !isInstalled, isInstalled, install }
}

export type Screen = "login" | "mode" | "manual" | "scanner-teacher" | "scanner-student" | "meeting-scanner" | "staff-scanner"
export type LoginMode = "operator" | "yayasan" | "staff"

export interface Session {
  schoolId: number
  schoolName: string
  pin: string
  loginMode: LoginMode
}

export const STATUS_COLORS: Record<string, string> = {
  Hadir: "bg-emerald-500 text-white border-emerald-500",
  Sakit: "bg-yellow-400 text-white border-yellow-400",
  Izin: "bg-blue-500 text-white border-blue-500",
  Alpa: "bg-red-500 text-white border-red-500",
}

export const STATUS_OUTLINE: Record<string, string> = {
  Hadir: "border-emerald-300 text-emerald-700 hover:bg-emerald-50",
  Sakit: "border-yellow-300 text-yellow-700 hover:bg-yellow-50",
  Izin: "border-blue-300 text-blue-700 hover:bg-blue-50",
  Alpa: "border-red-300 text-red-700 hover:bg-red-50",
}
