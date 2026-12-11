import { RouterProvider } from 'react-router/dom'
import { AuthProvider } from '../shared/auth/AuthProvider'
import Notifications from '../shared/ui/Notifications'
import { router } from './router'

export default function App() {
  return (
    <AuthProvider>
      <Notifications />
      <RouterProvider router={router} />
    </AuthProvider>
  )
}
