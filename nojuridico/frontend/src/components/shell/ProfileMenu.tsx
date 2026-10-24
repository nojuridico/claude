"use client"

import * as React from "react"
import { User as UserIcon, LogOut, ChevronDown } from "lucide-react"

import { cn } from "@/lib/utils"
import { Button } from "@/components/ui/button"
import { Avatar, AvatarFallback } from "@/components/ui/avatar"
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from "@/components/ui/dropdown-menu"

export interface ProfileMenuProps {
  userName: string
  roleLabel: string
  onProfileClick: () => void
  onLogout: () => void
}

export function ProfileMenu({ userName, roleLabel, onProfileClick, onLogout }: ProfileMenuProps) {
  const initials = userName
    .split(" ")
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase() ?? "")
    .join("")

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" className="h-auto gap-2.5 px-2 py-1.5">
          <Avatar>
            <AvatarFallback className="bg-primary text-xs text-primary-foreground">
              {initials || <UserIcon size={16} />}
            </AvatarFallback>
          </Avatar>
          <div className="hidden text-left sm:block">
            <p className="text-xs leading-none font-semibold">{userName}</p>
            <p className="mt-1 text-[10px] font-semibold tracking-wide text-primary uppercase">
              {roleLabel}
            </p>
          </div>
          <ChevronDown size={14} className="text-muted-foreground" />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className={cn("ds", "w-52")}>
        <DropdownMenuItem onClick={onProfileClick}>
          <UserIcon size={16} />
          Meu Perfil
        </DropdownMenuItem>
        <DropdownMenuSeparator />
        <DropdownMenuItem variant="destructive" onClick={onLogout}>
          <LogOut size={16} />
          Sair
        </DropdownMenuItem>
      </DropdownMenuContent>
    </DropdownMenu>
  )
}

export default ProfileMenu
