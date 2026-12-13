const offerTime = new Intl.DateTimeFormat('vi-VN', {
    timeZone: 'Asia/Ho_Chi_Minh', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
})

export function offerScheduleHours(startsAt?: string | null, endsAt?: string | null): string[] {
    const hours: string[] = []
    if (startsAt) hours.push(`Bắt đầu ${offerTime.format(new Date(startsAt))}`)
    if (endsAt) hours.push(`Kết thúc ${offerTime.format(new Date(endsAt))}`)
    return hours
}
