import { CameraView, useCameraPermissions } from 'expo-camera';
import * as SecureStore from 'expo-secure-store';
import { StatusBar } from 'expo-status-bar';
import * as WebBrowser from 'expo-web-browser';
import { WebView } from 'react-native-webview';
import { SafeAreaProvider, SafeAreaView } from 'react-native-safe-area-context';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  AppState,
  KeyboardAvoidingView,
  Modal,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  TextInput,
  View,
} from 'react-native';

const DEFAULT_API =
  Platform.OS === 'web'
    ? 'http://localhost/School%20Library%20Management/api.php'
    : 'http://10.20.2.135/School%20Library%20Management/api.php';
const TOKEN_KEY = 'campus-library-api-token';
const API_KEY = 'campus-library-api-url';
const USER_KEY = 'campus-library-user';
const PASSWORD_KEY = 'campus-library-password';
const REFRESH_INTERVAL = 30_000;

type User = {
  id: number;
  name: string;
  email: string;
  role: string;
  member_id?: number;
  member_no?: string;
  expiry_date?: string;
  member_status?: string;
};

type Book = {
  id: number;
  isbn: string | null;
  title: string;
  authors: string;
  publisher: string | null;
  category: string | null;
  publication_year: string | null;
  description: string | null;
  available_copies: string | number;
  loaned_copies: string | number;
  reserved_copies: string | number;
  total_copies: string | number;
  has_ebook: string | number | boolean;
};

type Loan = {
  id: number;
  loan_date: string;
  due_date: string;
  return_date: string | null;
  copy_no: string;
  shelf: string | null;
  book_id: number;
  title: string;
  isbn: string | null;
  has_ebook: string | number | boolean;
  authors: string;
  overdue_days: string | number;
};

type Reservation = {
  id: number;
  book_id: number;
  reserved_at: string;
  status: 'waiting' | 'ready';
  title: string;
  isbn: string | null;
  copy_no: string | null;
  queue_position: number | string;
};

type Fine = {
  id: number;
  loan_id: number;
  amount: string | number;
  reason: string;
  paid: string | number;
  created_at: string;
  title: string;
  due_date: string;
  return_date: string | null;
  member_no?: string;
  member_name?: string;
};

type Notification = {
  id: number;
  message: string;
  type: string;
  is_read: string | number;
  created_at: string;
};

type StaffLoan = {
  id: number;
  due_date: string;
  copy_no: string;
  member_no: string;
  member_name: string;
  title: string;
  overdue_days: number | string;
};

type CirculationRequest = {
  id: number;
  request_type: 'borrow' | 'return';
  status: 'pending' | 'completed' | 'declined' | 'cancelled';
  book_id: number | null;
  loan_id: number | null;
  created_at: string;
  title: string;
  copy_no?: string | null;
  member_no?: string;
  member_name?: string;
};

type PdfReader = {
  title: string;
  url: string;
};

type Tab = 'Catalog' | 'My loans' | 'Account' | 'Circulation';
type Snapshot = {
  books: Book[];
  loans: Loan[];
  reservations: Reservation[];
  fines: Fine[];
  notifications: Notification[];
  staffLoans: StaffLoan[];
  circulationRequests: CirculationRequest[];
};

const emptySnapshot: Snapshot = {
  books: [],
  loans: [],
  reservations: [],
  fines: [],
  notifications: [],
  staffLoans: [],
  circulationRequests: [],
};

function asCount(value: string | number): number {
  const parsed = Number(value);
  return Number.isFinite(parsed) ? parsed : 0;
}

function dateLabel(value: string): string {
  const parsed = new Date(`${value.slice(0, 10)}T12:00:00`);
  return Number.isNaN(parsed.getTime())
    ? value
    : parsed.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}

function endpointUrl(base: string, route: string, params?: Record<string, string>): string {
  const query = new URLSearchParams({ route, ...params }).toString();
  return `${base.replace(/\/+$/, '')}?${query}`;
}

function isDeviceLocalApi(base: string): boolean {
  return /\/\/(localhost|127\.0\.0\.1|10\.0\.2\.2)(?::\d+)?\//i.test(base);
}

async function apiRequest<T>(
  base: string,
  route: string,
  token?: string,
  options: { method?: string; body?: Record<string, unknown>; params?: Record<string, string> } = {},
): Promise<T> {
  let response: Response;
  try {
    response = await fetch(endpointUrl(base, route, options.params), {
      method: options.method ?? 'GET',
      headers: {
        Accept: 'application/json',
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      ...(options.body ? { body: JSON.stringify(options.body) } : {}),
    });
  } catch {
    throw new Error(
      'Could not reach the library server. Check the server address, ensure Apache and MySQL are running, and confirm your device is on the same network.',
    );
  }
  let result: { error?: string } & T;
  try {
    result = (await response.json()) as { error?: string } & T;
  } catch {
    throw new Error('The library server returned an invalid response. Check that its API is installed.');
  }
  if (!response.ok) {
    if (response.status === 401 && token) {
      throw new Error('Your session has expired. Sign in again.');
    }
    throw new Error(result.error || `The request failed (${response.status}).`);
  }
  return result;
}

async function saveSecure(key: string, value: string): Promise<void> {
  if (Platform.OS !== 'web') await SecureStore.setItemAsync(key, value);
}

async function readSecure(key: string): Promise<string | null> {
  if (Platform.OS !== 'web') return SecureStore.getItemAsync(key);
  return null;
}

async function clearSecure(key: string): Promise<void> {
  if (Platform.OS !== 'web') await SecureStore.deleteItemAsync(key);
}

function BookCover({ title, category, large = false }: { title: string; category?: string | null; large?: boolean }) {
  const initials = title
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0])
    .join('')
    .toUpperCase();
  return (
    <View style={[styles.cover, large && styles.coverLarge]}>
      <Text style={[styles.coverInitials, large && styles.coverInitialsLarge]}>{initials || 'BK'}</Text>
      <View style={styles.coverRule} />
      <Text style={styles.coverLabel} numberOfLines={2}>{category || 'Library book'}</Text>
    </View>
  );
}

function SectionTitle({ title, action, onAction }: { title: string; action?: string; onAction?: () => void }) {
  return (
    <View style={styles.sectionHeading}>
      <Text style={styles.sectionTitle}>{title}</Text>
      {action ? <Pressable onPress={onAction}><Text style={styles.sectionAction}>{action}</Text></Pressable> : null}
    </View>
  );
}

function Scanner({
  visible,
  onClose,
  onScan,
}: {
  visible: boolean;
  onClose: () => void;
  onScan: (value: string) => void;
}) {
  const [permission, requestPermission] = useCameraPermissions();
  const handled = useRef(false);

  useEffect(() => {
    if (visible) {
      handled.current = false;
      if (!permission?.granted) void requestPermission();
    }
  }, [permission?.granted, requestPermission, visible]);

  return (
    <Modal visible={visible} animationType="slide" onRequestClose={onClose}>
      <View style={styles.scannerScreen}>
        {permission?.granted ? (
          <CameraView
            style={StyleSheet.absoluteFill}
            facing="back"
            barcodeScannerSettings={{
              barcodeTypes: ['ean13', 'ean8', 'upc_a', 'upc_e', 'code128', 'code39', 'qr'],
            }}
            onBarcodeScanned={({ data }) => {
              if (handled.current) return;
              handled.current = true;
              onScan(data.trim());
            }}
          />
        ) : (
          <View style={styles.cameraNotice}>
            <Text style={styles.cardTitle}>Camera access is needed</Text>
            <Text style={styles.mutedText}>Allow camera access in your device settings to scan ISBNs and barcodes.</Text>
          </View>
        )}
        <View style={styles.scannerHeader}>
          <Pressable accessibilityLabel="Close scanner" onPress={onClose} style={styles.scannerClose}>
            <Text style={styles.scannerCloseText}>×</Text>
          </Pressable>
          <Text style={styles.scannerTitle}>SCAN BARCODE</Text>
          <View style={styles.scannerSpacer} />
        </View>
        <View pointerEvents="none" style={styles.scanFrame}><View style={styles.scanLine} /></View>
        <Text style={styles.scannerHint}>Align the ISBN or library barcode inside the frame</Text>
      </View>
    </Modal>
  );
}

function LibraryApp() {
  const [apiBase, setApiBase] = useState(DEFAULT_API);
  const [serverAddress, setServerAddress] = useState(DEFAULT_API);
  const [token, setToken] = useState<string | null>(null);
  const [user, setUser] = useState<User | null>(null);
  const [booting, setBooting] = useState(true);
  const [authMode, setAuthMode] = useState<'sign-in' | 'register'>('sign-in');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [fullName, setFullName] = useState('');
  const [authBusy, setAuthBusy] = useState(false);
  const [authError, setAuthError] = useState('');
  const [snapshot, setSnapshot] = useState<Snapshot>(emptySnapshot);
  const [catalogBusy, setCatalogBusy] = useState(false);
  const [hasMoreBooks, setHasMoreBooks] = useState(false);
  const [catalogRefreshKey, setCatalogRefreshKey] = useState(0);
  const [dataError, setDataError] = useState('');
  const [refreshing, setRefreshing] = useState(false);
  const [query, setQuery] = useState('');
  const [tab, setTab] = useState<Tab>('Catalog');
  const [selectedBook, setSelectedBook] = useState<Book | null>(null);
  const [pdfReader, setPdfReader] = useState<PdfReader | null>(null);
  const [scannerFor, setScannerFor] = useState<'catalog' | 'checkout-member' | 'checkout-copy' | 'return-copy' | null>(null);
  const [memberNo, setMemberNo] = useState('');
  const [copyNo, setCopyNo] = useState('');
  const [operationBusy, setOperationBusy] = useState(false);
  const [selectedBorrowRequestId, setSelectedBorrowRequestId] = useState<number | null>(null);
  const catalogRequestId = useRef(0);

  const isStaff = user?.role === 'admin' || user?.role === 'librarian';
  const activeFines = useMemo(
    () => snapshot.fines.filter((fine) => Number(fine.paid) === 0),
    [snapshot.fines],
  );
  const filteredBooks = snapshot.books;

  const loadSnapshot = useCallback(async (currentToken: string, currentBase = apiBase, quiet = false) => {
    if (!quiet) setRefreshing(true);
    setDataError('');
    try {
      if (user && (user.role === 'admin' || user.role === 'librarian')) {
        const [notificationsResult, loansResult, requestsResult] = await Promise.all([
          apiRequest<{ notifications: Notification[] }>(currentBase, 'notifications', currentToken),
          apiRequest<{ loans: StaffLoan[] }>(currentBase, 'staff/loans', currentToken),
          apiRequest<{ requests: CirculationRequest[] }>(currentBase, 'staff/circulation-requests', currentToken),
        ]);
        const finesResult = await apiRequest<{ fines: Fine[] }>(currentBase, 'staff/fines', currentToken);
        setSnapshot((current) => ({
          ...current,
          notifications: notificationsResult.notifications,
          staffLoans: loansResult.loans,
          fines: finesResult.fines,
          circulationRequests: requestsResult.requests,
        }));
      } else {
        const [notificationsResult, loansResult, reservationsResult, finesResult, requestsResult] = await Promise.all([
          apiRequest<{ notifications: Notification[] }>(currentBase, 'notifications', currentToken),
          apiRequest<{ loans: Loan[] }>(currentBase, 'loans', currentToken),
          apiRequest<{ reservations: Reservation[] }>(currentBase, 'reservations', currentToken),
          apiRequest<{ fines: Fine[] }>(currentBase, 'fines', currentToken),
          apiRequest<{ requests: CirculationRequest[] }>(currentBase, 'circulation-requests', currentToken),
        ]);
        setSnapshot((current) => ({
          ...current,
          notifications: notificationsResult.notifications,
          loans: loansResult.loans,
          reservations: reservationsResult.reservations,
          fines: finesResult.fines,
          staffLoans: [],
          circulationRequests: requestsResult.requests,
        }));
      }
    } catch (error) {
      setDataError(error instanceof Error ? error.message : 'Could not refresh library data.');
    } finally {
      if (!quiet) setRefreshing(false);
    }
  }, [apiBase, user]);

  useEffect(() => {
    if (!token) return;
    const requestId = ++catalogRequestId.current;
    setHasMoreBooks(false);
    setSnapshot((current) => ({ ...current, books: [] }));
    const timer = setTimeout(() => {
      setCatalogBusy(true);
      const params = { limit: '100', ...(query.trim() ? { q: query.trim() } : {}) };
      void apiRequest<{ books: Book[] }>(apiBase, 'books', token, { params })
        .then((result) => {
          if (catalogRequestId.current !== requestId) return;
          setSnapshot((current) => ({ ...current, books: result.books }));
          setHasMoreBooks(result.books.length === 100);
          setDataError('');
        })
        .catch((error: unknown) => {
          if (catalogRequestId.current === requestId) {
            setDataError(error instanceof Error ? error.message : 'Could not load the catalogue.');
          }
        })
        .finally(() => {
          if (catalogRequestId.current === requestId) setCatalogBusy(false);
        });
    }, 300);
    return () => clearTimeout(timer);
  }, [apiBase, catalogRefreshKey, query, token]);

  const loadMoreBooks = async () => {
    if (!token || catalogBusy || !hasMoreBooks) return;
    const requestId = catalogRequestId.current;
    setCatalogBusy(true);
    try {
      const result = await apiRequest<{ books: Book[] }>(apiBase, 'books', token, {
        params: {
          limit: '100',
          offset: String(snapshot.books.length),
          ...(query.trim() ? { q: query.trim() } : {}),
        },
      });
      if (catalogRequestId.current !== requestId) return;
      setSnapshot((current) => ({ ...current, books: [...current.books, ...result.books] }));
      setHasMoreBooks(result.books.length === 100);
    } catch (error) {
      setDataError(error instanceof Error ? error.message : 'Could not load more titles.');
    } finally {
      if (catalogRequestId.current === requestId) setCatalogBusy(false);
    }
  };

  useEffect(() => {
    let mounted = true;
    void (async () => {
      try {
        const [storedApi, storedToken] = await Promise.all([
          readSecure(API_KEY),
          readSecure(TOKEN_KEY),
        ]);
        const [storedUser, storedPassword] = await Promise.all([
          readSecure(USER_KEY),
          readSecure(PASSWORD_KEY),
        ]);
        if (!mounted) return;
        const configuredApi = storedApi && !(Platform.OS !== 'web' && isDeviceLocalApi(storedApi))
          ? storedApi
          : DEFAULT_API;
        setApiBase(configuredApi);
        setServerAddress(configuredApi);
        if (storedPassword) {
          setPassword(storedPassword);
        }
        if (storedUser) {
          try {
            const savedUser = JSON.parse(storedUser) as User;
            setEmail(savedUser.email);
          } catch {
            await clearSecure(USER_KEY);
          }
        }
        if (storedToken) {
          const base = configuredApi;
          setToken(storedToken);
          if (storedUser) {
            try {
              setUser(JSON.parse(storedUser) as User);
            } catch {
              // Invalid cached user data is cleared above.
            }
          }
          try {
            const result = await apiRequest<{ user: User }>(base, 'me', storedToken);
            if (!mounted) return;
            setUser(result.user);
            await saveSecure(USER_KEY, JSON.stringify(result.user));
          } catch (error) {
            if (error instanceof Error && error.message === 'Your session has expired. Sign in again.') {
              await Promise.all([clearSecure(TOKEN_KEY), clearSecure(USER_KEY)]);
              setToken(null);
              setUser(null);
            } else if (error instanceof Error) {
              setDataError(error.message);
            }
          }
        }
      } finally {
        if (mounted) setBooting(false);
      }
    })();
    return () => { mounted = false; };
  }, []);

  useEffect(() => {
    if (!token || !user) return;
    void loadSnapshot(token, apiBase);
  }, [apiBase, loadSnapshot, token, user]);

  useEffect(() => {
    if (!token || !user) return;
    const timer = setInterval(() => {
      if (AppState.currentState === 'active') {
        void loadSnapshot(token, apiBase, true);
        setCatalogRefreshKey((current) => current + 1);
      }
    }, REFRESH_INTERVAL);
    return () => clearInterval(timer);
  }, [apiBase, loadSnapshot, token, user]);

  const authenticate = async () => {
    setAuthError('');
    const base = serverAddress.trim().replace(/\/+$/, '');
    if (!/^https?:\/\//i.test(base)) {
      setAuthError('The library server address is not configured correctly.');
      return;
    }
    if (authMode === 'register' && fullName.trim().length < 2) {
      setAuthError('Enter your name to create a student account.');
      return;
    }
    setAuthBusy(true);
    try {
      const result = await apiRequest<{ token: string; user: User }>(
        base,
        authMode === 'register' ? 'auth/register' : 'auth/login',
        undefined,
        {
          method: 'POST',
          body: {
            ...(authMode === 'register' ? { name: fullName.trim() } : {}),
            email: email.trim(),
            password,
          },
        },
      );
      await Promise.all([
        saveSecure(TOKEN_KEY, result.token),
        saveSecure(API_KEY, base),
        saveSecure(USER_KEY, JSON.stringify(result.user)),
        saveSecure(PASSWORD_KEY, password),
      ]);
      setApiBase(base);
      setServerAddress(base);
      setToken(result.token);
      setUser(result.user);
      setTab('Catalog');
      setPassword('');
    } catch (error) {
      setAuthError(error instanceof Error ? error.message : 'Sign in failed.');
    } finally {
      setAuthBusy(false);
    }
  };

  const signOut = async () => {
    if (token) {
      try {
        await apiRequest(apiBase, 'auth/logout', token, { method: 'POST', body: {} });
      } catch {
        // Local credentials are still cleared if the server cannot be reached.
      }
    }
    await clearSecure(TOKEN_KEY);
    await clearSecure(USER_KEY);
    setToken(null);
    setUser(null);
    setSnapshot(emptySnapshot);
    setQuery('');
    setHasMoreBooks(false);
    setSelectedBook(null);
    setPdfReader(null);
    setTab('Catalog');
  };

  const runOperation = async (
    route: string,
    body: Record<string, unknown>,
    successMessage: string,
  ) => {
    if (!token) return;
    setOperationBusy(true);
    try {
      await apiRequest(apiBase, route, token, { method: 'POST', body });
      Alert.alert('Complete', successMessage);
      setSelectedBook(null);
      await loadSnapshot(token, apiBase, true);
      setCatalogRefreshKey((current) => current + 1);
    } catch (error) {
      Alert.alert('Could not complete action', error instanceof Error ? error.message : 'Please try again.');
    } finally {
      setOperationBusy(false);
    }
  };

  const reserveBook = async (book: Book) => {
    await runOperation('reservations', { book_id: book.id }, 'Your reservation is in the library queue.');
  };

  const openEbook = async (book: { id: number; title: string }) => {
    if (!token) return;
    try {
      const result = await apiRequest<{ access_token: string }>(
        apiBase,
        `ebooks/${book.id}/access`,
        token,
        { method: 'POST', body: {} },
      );
      const readerUrl = endpointUrl(apiBase, `ebooks/${book.id}`, { access_token: result.access_token });
      if (Platform.OS === 'web') {
        Alert.alert('E-book ready', 'Open the PDF in a new browser tab.', [
          { text: 'Cancel', style: 'cancel' },
          { text: 'Open e-book', onPress: () => { void WebBrowser.openBrowserAsync(readerUrl); } },
        ]);
        return;
      }
      setPdfReader({ title: book.title, url: readerUrl });
    } catch (error) {
      Alert.alert('Could not open e-book', error instanceof Error ? error.message : 'Please try again.');
    }
  };

  const cancelReservation = (reservation: Reservation) => {
    if (!token) return;
    Alert.alert('Cancel reservation?', `Remove your reservation for “${reservation.title}”?`, [
      { text: 'Keep reservation', style: 'cancel' },
      {
        text: 'Cancel reservation',
        style: 'destructive',
        onPress: async () => {
          setOperationBusy(true);
          try {
            await apiRequest(apiBase, `reservations/${reservation.id}`, token, { method: 'DELETE' });
            await loadSnapshot(token, apiBase, true);
            setCatalogRefreshKey((current) => current + 1);
          } catch (error) {
            Alert.alert('Could not cancel', error instanceof Error ? error.message : 'Please try again.');
          } finally {
            setOperationBusy(false);
          }
        },
      },
    ]);
  };

  const submitCirculationRequest = async (requestType: 'borrow' | 'return', id: number, title: string) => {
    if (!token) return;
    setOperationBusy(true);
    try {
      await apiRequest(apiBase, 'circulation-requests', token, {
        method: 'POST',
        body: requestType === 'borrow' ? { request_type: requestType, book_id: id } : { request_type: requestType, loan_id: id },
      });
      setSelectedBook(null);
      await loadSnapshot(token, apiBase, true);
      Alert.alert('Request sent', `Your ${requestType} request for “${title}” was sent to library staff.`);
    } catch (error) {
      Alert.alert('Could not send request', error instanceof Error ? error.message : 'Please try again.');
    } finally {
      setOperationBusy(false);
    }
  };

  const cancelCirculationRequest = (request: CirculationRequest) => {
    if (!token) return;
    Alert.alert('Cancel request?', `Cancel your ${request.request_type} request for “${request.title}”?`, [
      { text: 'Keep request', style: 'cancel' },
      {
        text: 'Cancel request',
        style: 'destructive',
        onPress: async () => {
          try {
            await apiRequest(apiBase, `circulation-requests/${request.id}`, token, { method: 'DELETE' });
            await loadSnapshot(token, apiBase, true);
          } catch (error) {
            Alert.alert('Could not cancel request', error instanceof Error ? error.message : 'Please try again.');
          }
        },
      },
    ]);
  };

  const declineCirculationRequest = async (request: CirculationRequest) => {
    if (!token) return;
    try {
      await apiRequest(apiBase, 'staff/circulation-requests/decline', token, {
        method: 'POST',
        body: { request_id: request.id },
      });
      await loadSnapshot(token, apiBase, true);
    } catch (error) {
      Alert.alert('Could not decline request', error instanceof Error ? error.message : 'Please try again.');
    }
  };

  const circulationAction = async (kind: 'checkout' | 'return', requestId?: number, requestedCopyNo?: string) => {
    const actionCopyNo = requestedCopyNo ?? copyNo;
    if (kind === 'checkout' && (!memberNo.trim() || !copyNo.trim())) {
      Alert.alert('Member and copy required', 'Enter or scan both the member number and copy barcode.');
      return;
    }
    if (kind === 'return' && !actionCopyNo.trim()) {
      Alert.alert('Copy barcode required', 'Enter or scan the copy barcode to return.');
      return;
    }
    const route = kind === 'checkout' ? 'staff/checkout' : 'staff/return';
    const body = kind === 'checkout'
      ? { member_no: memberNo.trim(), copy_no: copyNo.trim(), ...(requestId ? { request_id: requestId } : {}) }
      : { copy_no: actionCopyNo.trim(), ...(requestId ? { request_id: requestId } : {}) };
    setOperationBusy(true);
    try {
      const result = await apiRequest<{
        due_date?: string;
        overdue_days?: number;
        fine_amount?: number;
        reservation_ready?: boolean;
      }>(apiBase, route, token ?? undefined, { method: 'POST', body });
      setCopyNo('');
      if (kind === 'checkout') {
        setMemberNo('');
        setSelectedBorrowRequestId(null);
      }
      const message = kind === 'checkout'
        ? `Checkout recorded. Due ${dateLabel(result.due_date ?? '')}.`
        : `Return recorded.${result.fine_amount ? ` Overdue by ${result.overdue_days} day(s); fine ${result.fine_amount}.` : ''}${result.reservation_ready ? ' The next reservation is ready for pickup.' : ''}`;
      Alert.alert('Circulation updated', message);
      if (token) {
        await loadSnapshot(token, apiBase, true);
        setCatalogRefreshKey((current) => current + 1);
      }
    } catch (error) {
      Alert.alert('Circulation failed', error instanceof Error ? error.message : 'Please try again.');
    } finally {
      setOperationBusy(false);
    }
  };

  const markFineSettled = (fine: Fine) => {
    Alert.alert(
      'Record payment at desk?',
      `Record ${fine.amount} as paid for “${fine.title}”? This records a payment received by library staff; it does not charge a card.`,
      [
        { text: 'Cancel', style: 'cancel' },
        {
          text: 'Record payment',
          onPress: () => void runOperation('staff/settle-fine', { fine_id: fine.id }, 'Payment was recorded.'),
        },
      ],
    );
  };

  const markNotificationRead = async (notification: Notification) => {
    if (!token || Number(notification.is_read) === 1) return;
    try {
      await apiRequest(apiBase, `notifications/${notification.id}/read`, token, {
        method: 'POST',
        body: {},
      });
      setSnapshot((current) => ({
        ...current,
        notifications: current.notifications.map((item) =>
          item.id === notification.id ? { ...item, is_read: 1 } : item,
        ),
      }));
    } catch (error) {
      setDataError(error instanceof Error ? error.message : 'Could not update the notification.');
    }
  };

  const handleScan = (value: string) => {
    setScannerFor(null);
    if (scannerFor === 'catalog') {
      setQuery(value);
      setTab('Catalog');
    } else if (scannerFor === 'checkout-member') {
      setMemberNo(value);
    } else {
      setCopyNo(value);
    }
  };

  if (booting) {
    return (
      <SafeAreaView edges={['top', 'bottom']} style={styles.safeArea}>
        <StatusBar style="dark" />
        <View style={styles.centered}><ActivityIndicator color="#234F43" /><Text style={styles.mutedText}>Connecting to your library…</Text></View>
      </SafeAreaView>
    );
  }

  if (!token || !user) {
    return (
      <SafeAreaView edges={['top', 'bottom']} style={styles.safeArea}>
        <StatusBar style="dark" />
        <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={styles.authPage}>
          <View style={styles.brandRow}>
            <View style={styles.brandMark}><Text style={styles.brandMarkText}>L</Text></View>
            <View><Text style={styles.brandName}>CAMPUS LIBRARY</Text><Text style={styles.brandSubline}>YOUR SCHOOL, YOUR STORIES</Text></View>
          </View>
          <ScrollView keyboardShouldPersistTaps="handled" contentContainerStyle={styles.authContent}>
            <Text style={styles.eyebrow}>THE LIBRARY, IN YOUR POCKET</Text>
            <Text style={styles.authTitle}>{authMode === 'sign-in' ? 'Welcome back.' : 'Join the library.'}</Text>
            <Text style={styles.mutedText}>
              {authMode === 'sign-in' ? 'Sign in with your school library account.' : 'Create a student membership to get started.'}
            </Text>
            <View style={styles.authCard}>
              {authMode === 'register' ? (
                <>
                  <Text style={styles.inputLabel}>FULL NAME</Text>
                  <TextInput value={fullName} onChangeText={setFullName} placeholder="Your name" style={styles.textInput} autoCapitalize="words" />
                </>
              ) : null}
              <Text style={styles.inputLabel}>SCHOOL EMAIL</Text>
              <TextInput
                accessibilityLabel="School email"
                autoCapitalize="none"
                autoComplete="email"
                keyboardType="email-address"
                value={email}
                onChangeText={setEmail}
                placeholder="you@school.edu"
                placeholderTextColor="#9AA29C"
                style={styles.textInput}
              />
              <Text style={styles.inputLabel}>PASSWORD</Text>
              <View style={styles.passwordInputRow}>
                <TextInput
                  accessibilityLabel="Password"
                  secureTextEntry={!showPassword}
                  value={password}
                  onChangeText={setPassword}
                  placeholder={authMode === 'register' ? 'At least 10 characters' : 'Your password'}
                  placeholderTextColor="#9AA29C"
                  style={styles.passwordTextInput}
                  onSubmitEditing={() => void authenticate()}
                />
                <Pressable
                  accessibilityRole="button"
                  accessibilityLabel={showPassword ? 'Hide password' : 'Show password'}
                  onPress={() => setShowPassword((visible) => !visible)}
                  style={styles.passwordToggle}
                >
                  <Text style={styles.passwordToggleText}>{showPassword ? 'HIDE' : 'SHOW'}</Text>
                </Pressable>
              </View>
              {authError ? <Text accessibilityRole="alert" style={styles.authError}>{authError}</Text> : null}
              <Pressable disabled={authBusy} onPress={() => void authenticate()} style={[styles.primaryButton, authBusy && styles.disabledButton]}>
                {authBusy ? <ActivityIndicator color="#FFFFFF" /> : <Text style={styles.primaryButtonText}>{authMode === 'sign-in' ? 'SIGN IN' : 'CREATE STUDENT ACCOUNT'}</Text>}
              </Pressable>
              <Pressable onPress={() => { setAuthMode(authMode === 'sign-in' ? 'register' : 'sign-in'); setAuthError(''); setShowPassword(false); }}>
                <Text style={styles.authSwitch}>
                  {authMode === 'sign-in' ? 'New student? Create an account' : 'Already have an account? Sign in'}
                </Text>
              </Pressable>
            </View>
          </ScrollView>
        </KeyboardAvoidingView>
      </SafeAreaView>
    );
  }

  const tabs: Tab[] = isStaff
    ? ['Catalog', 'Circulation', 'Account']
    : ['Catalog', 'My loans', 'Account'];

  return (
    <SafeAreaView edges={['top', 'bottom']} style={styles.safeArea}>
      <StatusBar style="dark" />
      <View style={styles.appHeader}>
        <View style={styles.brandMark}><Text style={styles.brandMarkText}>L</Text></View>
        <View style={styles.brandTextWrap}>
          <Text style={styles.brandName}>CAMPUS LIBRARY</Text>
          <Text style={styles.brandSubline}>{user.role.toUpperCase()} · LIVE CATALOG</Text>
        </View>
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={`Refresh library data${refreshing ? ', loading' : ''}`}
          onPress={() => {
            if (!token) return;
            void loadSnapshot(token, apiBase);
            setCatalogRefreshKey((current) => current + 1);
          }}
          style={styles.refreshButton}
        >
          {refreshing ? <ActivityIndicator size="small" color="#315747" /> : <Text style={styles.refreshIcon}>↻</Text>}
        </Pressable>
        <View style={styles.notificationCount}>
          <Text style={styles.notificationCountText}>
            {snapshot.notifications.filter((item) => Number(item.is_read) === 0).length}
          </Text>
        </View>
      </View>

      {dataError ? (
        <Pressable onPress={() => token && void loadSnapshot(token, apiBase)} style={styles.errorBanner}>
          <Text style={styles.errorBannerText}>{dataError}  Tap to retry.</Text>
        </Pressable>
      ) : null}

      {tab === 'Catalog' ? (
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <Text style={styles.eyebrow}>THE SCHOOL CATALOG</Text>
          <Text style={styles.pageTitle}>Find your{'\n'}next read.</Text>
          <Text style={styles.pageSubtitle}>Search the live library collection.</Text>
          <View style={styles.searchRow}>
            <TextInput
              accessibilityLabel="Search the library catalog"
              placeholder="Title, author or ISBN"
              placeholderTextColor="#89918C"
              value={query}
              onChangeText={setQuery}
              style={styles.searchInput}
              returnKeyType="search"
              autoCapitalize="none"
            />
            <Pressable accessibilityRole="button" accessibilityLabel="Scan ISBN" onPress={() => setScannerFor('catalog')} style={styles.scanButton}>
              <Text style={styles.scanIcon}>▦</Text>
            </Pressable>
          </View>
          <SectionTitle title="Library collection" action={`${filteredBooks.length} TITLES`} />
          {filteredBooks.map((book) => {
            const available = asCount(book.available_copies);
            return (
              <Pressable key={book.id} onPress={() => setSelectedBook(book)} style={styles.bookRow}>
                <BookCover title={book.title} category={book.category} />
                <View style={styles.bookInfo}>
                  <Text style={styles.bookCategory}>{(book.category || 'GENERAL').toUpperCase()}</Text>
                  <Text style={styles.bookTitle} numberOfLines={2}>{book.title}</Text>
                  <Text style={styles.bookAuthor} numberOfLines={1}>{book.authors || 'Author not listed'}</Text>
                  <Text style={[styles.availability, available ? styles.availableText : styles.unavailableText]}>
                    {available ? `${available} ${available === 1 ? 'copy' : 'copies'} available` : 'No copies available'}
                    {asCount(book.reserved_copies) > 0 ? ` · ${asCount(book.reserved_copies)} held` : ''}
                  </Text>
                </View>
                <Text style={styles.chevron}>›</Text>
              </Pressable>
            );
          })}
          {filteredBooks.length === 0 ? (
            <View style={styles.emptyCard}>
              {catalogBusy ? <ActivityIndicator color="#234F43" /> : null}
              <Text style={styles.cardTitle}>{catalogBusy ? 'Searching the catalogue' : query ? 'No matching books' : 'The catalogue is empty'}</Text>
              {!catalogBusy ? <Text style={styles.mutedText}>{query ? 'Try another title, author, or ISBN.' : 'Ask library staff to add books to the collection.'}</Text> : null}
            </View>
          ) : null}
          {hasMoreBooks ? (
            <Pressable disabled={catalogBusy} onPress={() => void loadMoreBooks()} style={styles.secondaryButton}>
              {catalogBusy ? <ActivityIndicator color="#315747" /> : <Text style={styles.secondaryButtonText}>LOAD MORE TITLES</Text>}
            </Pressable>
          ) : null}
        </ScrollView>
      ) : null}

      {tab === 'My loans' ? (
        <ScrollView contentContainerStyle={styles.content}>
          <Text style={styles.eyebrow}>YOUR READING DESK</Text>
          <Text style={styles.pageTitle}>My loans.</Text>
          <Text style={styles.pageSubtitle}>Your loan status is shared with the library.</Text>
          <View style={styles.summaryCard}>
            <View><Text style={styles.summaryLabel}>ON LOAN</Text><Text style={styles.summaryValue}>{snapshot.loans.filter((loan) => !loan.return_date).length}</Text></View>
            <View style={styles.summaryRule} />
            <View><Text style={styles.summaryLabel}>RESERVATIONS</Text><Text style={styles.summaryValue}>{snapshot.reservations.length}</Text></View>
            <View style={styles.summaryRule} />
            <View><Text style={styles.summaryLabel}>OPEN FINES</Text><Text style={styles.summaryValue}>{activeFines.length}</Text></View>
          </View>
          <SectionTitle title="Checked out" />
          {snapshot.loans.filter((loan) => !loan.return_date).map((loan) => (
            <View key={loan.id} style={styles.dataCard}>
              <BookCover title={loan.title} />
              <View style={styles.dataCardBody}>
                <Text style={styles.bookTitle} numberOfLines={2}>{loan.title}</Text>
                <Text style={styles.bookAuthor}>Copy {loan.copy_no}</Text>
                <Text style={[styles.dueLabel, asCount(loan.overdue_days) > 0 && styles.errorText]}>
                  {asCount(loan.overdue_days) > 0
                    ? `${loan.overdue_days} DAYS OVERDUE`
                    : `DUE ${dateLabel(loan.due_date).toUpperCase()}`}
                </Text>
                {Number(loan.has_ebook) === 1 || loan.has_ebook === true ? (
                  <Pressable
                    accessibilityRole="button"
                    accessibilityLabel={`Read PDF: ${loan.title}`}
                    onPress={() => void openEbook(loan)}
                    style={styles.ebookButton}
                  >
                    <Text style={styles.ebookButtonText}>READ PDF</Text>
                  </Pressable>
                ) : null}
              </View>
              {snapshot.circulationRequests.some((request) =>
                request.request_type === 'return' && request.loan_id === loan.id && request.status === 'pending',
              ) ? (
                <Text style={styles.pendingBadge}>RETURN REQUESTED</Text>
              ) : (
                <Pressable
                  accessibilityRole="button"
                  disabled={operationBusy}
                  onPress={() => void submitCirculationRequest('return', loan.id, loan.title)}
                  style={styles.requestButton}
                >
                  <Text style={styles.requestButtonText}>REQUEST RETURN</Text>
                </Pressable>
              )}
            </View>
          ))}
          {snapshot.loans.filter((loan) => !loan.return_date).length === 0 ? (
            <View style={styles.emptyCard}><Text style={styles.cardTitle}>No active loans</Text><Text style={styles.mutedText}>Borrowing and returns are recorded by library staff.</Text></View>
          ) : null}
          <SectionTitle title="Reservations" />
          {snapshot.reservations.map((reservation) => (
            <View key={reservation.id} style={styles.reservationRow}>
              <View style={[styles.queueBadge, reservation.status === 'ready' && styles.queueBadgeReady]}>
                <Text style={styles.queueBadgeText}>{reservation.status === 'ready' ? '✓' : `#${reservation.queue_position}`}</Text>
              </View>
              <View style={styles.reservationBody}>
                <Text style={styles.bookTitle}>{reservation.title}</Text>
                <Text style={styles.bookAuthor}>
                  {reservation.status === 'ready' ? `Ready for pickup · copy ${reservation.copy_no}` : 'Waiting in reservation queue'}
                </Text>
              </View>
              <Pressable accessibilityLabel={`Cancel reservation for ${reservation.title}`} onPress={() => cancelReservation(reservation)}>
                <Text style={styles.cancelText}>×</Text>
              </Pressable>
            </View>
          ))}
          {snapshot.reservations.length === 0 ? <Text style={styles.mutedText}>No active reservations.</Text> : null}
          <SectionTitle title="Borrow and return requests" />
          {snapshot.circulationRequests.map((request) => (
            <View key={request.id} style={styles.requestRow}>
              <View style={styles.reservationBody}>
                <Text style={styles.bookTitle}>{request.request_type === 'borrow' ? 'Borrow' : 'Return'} · {request.title}</Text>
                <Text style={styles.bookAuthor}>
                  {request.status === 'pending' ? 'Waiting for library staff' : request.status[0].toUpperCase() + request.status.slice(1)}
                </Text>
              </View>
              {request.status === 'pending' ? (
                <Pressable accessibilityLabel={`Cancel ${request.request_type} request for ${request.title}`} onPress={() => cancelCirculationRequest(request)}>
                  <Text style={styles.cancelText}>×</Text>
                </Pressable>
              ) : null}
            </View>
          ))}
          {snapshot.circulationRequests.length === 0 ? <Text style={styles.mutedText}>No circulation requests yet.</Text> : null}
        </ScrollView>
      ) : null}

      {tab === 'Account' ? (
        <ScrollView contentContainerStyle={styles.content}>
          <Text style={styles.eyebrow}>LIBRARY MEMBERSHIP</Text>
          <Text style={styles.pageTitle}>Your account.</Text>
          <View style={styles.memberCard}>
            <Text style={styles.memberLabel}>{user.role.toUpperCase()} · {user.member_status?.toUpperCase() ?? 'LIBRARY ACCOUNT'}</Text>
            <Text style={styles.memberName}>{user.name}</Text>
            <Text style={styles.memberNumber}>{user.member_no ? `MEMBER NO. ${user.member_no}` : user.email}</Text>
            {user.expiry_date ? <Text style={styles.memberExpiry}>MEMBERSHIP UNTIL {dateLabel(user.expiry_date).toUpperCase()}</Text> : null}
          </View>
          <SectionTitle title="Fines and payments" />
          {isStaff ? (
            <View style={styles.emptyCard}><Text style={styles.mutedText}>Fine payments must be recorded by authorized staff at the library desk. Card payments are not processed in this app.</Text></View>
          ) : null}
          {activeFines.map((fine) => (
            <View key={fine.id} style={styles.fineCard}>
              <View style={styles.fineCopy}>
                <Text style={styles.bookTitle}>{fine.title}</Text>
                <Text style={styles.bookAuthor}>{fine.reason}</Text>
                <Text style={styles.fineNote}>Pay at the library desk.</Text>
              </View>
              <Text style={styles.fineAmount}>{fine.amount}</Text>
            </View>
          ))}
          {!isStaff && activeFines.length === 0 ? (
            <View style={styles.emptyCard}><Text style={styles.cardTitle}>No outstanding fines</Text><Text style={styles.mutedText}>Your library account is in good standing.</Text></View>
          ) : null}
          <SectionTitle title="Notifications" action={`${snapshot.notifications.length} TOTAL`} />
          {snapshot.notifications.slice(0, 8).map((item) => (
            <Pressable
              key={item.id}
              accessibilityRole="button"
              accessibilityLabel={`Mark notification as read: ${item.message}`}
              onPress={() => void markNotificationRead(item)}
              style={styles.notificationRow}
            >
              <View style={[styles.notificationDot, Number(item.is_read) === 0 && styles.notificationDotUnread]} />
              <View style={styles.notificationBody}>
                <Text style={styles.notificationMessage}>{item.message}</Text>
                <Text style={styles.bookAuthor}>{dateLabel(item.created_at)}</Text>
              </View>
            </Pressable>
          ))}
          {snapshot.notifications.length === 0 ? <Text style={styles.mutedText}>No library notifications yet.</Text> : null}
          <Pressable onPress={() => void signOut()} style={styles.signOutButton}>
            <Text style={styles.signOutText}>SIGN OUT</Text>
          </Pressable>
          <Text style={styles.apiAddress}>Connected to {apiBase}</Text>
        </ScrollView>
      ) : null}

      {tab === 'Circulation' && isStaff ? (
        <ScrollView contentContainerStyle={styles.content} keyboardShouldPersistTaps="handled">
          <Text style={styles.eyebrow}>STAFF WORKSPACE</Text>
          <Text style={styles.pageTitle}>Circulation.</Text>
          <Text style={styles.pageSubtitle}>Scan a member card and copy barcode to check out books.</Text>
          <SectionTitle title="Member requests" action={`${snapshot.circulationRequests.length} PENDING`} />
          {snapshot.circulationRequests.map((request) => (
            <View key={request.id} style={styles.requestCard}>
              <View style={styles.dataCardBody}>
                <Text style={styles.bookTitle}>{request.request_type === 'borrow' ? 'Borrow' : 'Return'} · {request.title}</Text>
                <Text style={styles.bookAuthor}>{request.member_name} · {request.member_no}</Text>
                {request.request_type === 'return' ? <Text style={styles.bookAuthor}>Copy {request.copy_no}</Text> : null}
              </View>
              {request.request_type === 'borrow' ? (
                <Pressable
                  accessibilityRole="button"
                  onPress={() => {
                    setMemberNo(request.member_no ?? '');
                    setCopyNo('');
                    setSelectedBorrowRequestId(request.id);
                  }}
                  style={styles.requestButton}
                >
                  <Text style={styles.requestButtonText}>LOAD</Text>
                </Pressable>
              ) : (
                <Pressable
                  accessibilityRole="button"
                  onPress={() => Alert.alert(
                    'Confirm physical return',
                    `Record the return of “${request.title}” only after staff has received the copy.`,
                    [
                      { text: 'Cancel', style: 'cancel' },
                      { text: 'Record return', onPress: () => void circulationAction('return', request.id, request.copy_no ?? '') },
                    ],
                  )}
                  style={styles.requestButton}
                >
                  <Text style={styles.requestButtonText}>RECEIVED</Text>
                </Pressable>
              )}
              <Pressable accessibilityLabel={`Decline request for ${request.title}`} onPress={() => void declineCirculationRequest(request)}>
                <Text style={styles.cancelText}>×</Text>
              </Pressable>
            </View>
          ))}
          {snapshot.circulationRequests.length === 0 ? <Text style={styles.mutedText}>No pending member requests.</Text> : null}
          <View style={styles.authCard}>
            <SectionTitle title="Check out a copy" />
            {selectedBorrowRequestId ? (
              <View style={styles.scanInputRow}>
                <Text style={[styles.mutedText, styles.requestHint]}>Scan an available copy for the selected request.</Text>
                <Pressable accessibilityRole="button" onPress={() => setSelectedBorrowRequestId(null)}>
                  <Text style={styles.sectionAction}>CLEAR</Text>
                </Pressable>
              </View>
            ) : null}
            <Text style={styles.inputLabel}>MEMBER NUMBER</Text>
            <View style={styles.scanInputRow}>
              <TextInput
                autoCapitalize="characters"
                value={memberNo}
                onChangeText={(value) => {
                  setMemberNo(value);
                  if (selectedBorrowRequestId) setSelectedBorrowRequestId(null);
                }}
                placeholder="e.g. STU-000123"
                style={styles.textInputInline}
              />
              <Pressable accessibilityLabel="Scan member barcode" onPress={() => setScannerFor('checkout-member')} style={styles.inlineScanButton}><Text style={styles.inlineScanText}>▦</Text></Pressable>
            </View>
            <Text style={styles.inputLabel}>COPY BARCODE</Text>
            <View style={styles.scanInputRow}>
              <TextInput autoCapitalize="characters" value={copyNo} onChangeText={setCopyNo} placeholder="e.g. CL-12-34" style={styles.textInputInline} />
              <Pressable accessibilityLabel="Scan copy barcode" onPress={() => setScannerFor('checkout-copy')} style={styles.inlineScanButton}><Text style={styles.inlineScanText}>▦</Text></Pressable>
            </View>
            <Pressable disabled={operationBusy} onPress={() => void circulationAction('checkout', selectedBorrowRequestId ?? undefined)} style={[styles.primaryButton, operationBusy && styles.disabledButton]}>
              {operationBusy ? <ActivityIndicator color="#FFFFFF" /> : <Text style={styles.primaryButtonText}>{selectedBorrowRequestId ? 'COMPLETE BORROW REQUEST' : 'CHECK OUT · 14 DAYS'}</Text>}
            </Pressable>
          </View>
          <View style={styles.authCard}>
            <SectionTitle title="Return a copy" />
            <Text style={styles.inputLabel}>COPY BARCODE</Text>
            <View style={styles.scanInputRow}>
              <TextInput autoCapitalize="characters" value={copyNo} onChangeText={setCopyNo} placeholder="Scan or enter copy number" style={styles.textInputInline} />
              <Pressable accessibilityLabel="Scan returned copy barcode" onPress={() => setScannerFor('return-copy')} style={styles.inlineScanButton}><Text style={styles.inlineScanText}>▦</Text></Pressable>
            </View>
            <Pressable disabled={operationBusy} onPress={() => void circulationAction('return')} style={[styles.secondaryButton, operationBusy && styles.disabledButton]}>
              <Text style={styles.secondaryButtonText}>RECORD RETURN</Text>
            </Pressable>
            <Text style={styles.mutedText}>Overdue fines are calculated automatically. The next reservation is placed on hold and the member is notified.</Text>
          </View>
          <SectionTitle title="Currently overdue" action={`${snapshot.staffLoans.filter((loan) => asCount(loan.overdue_days) > 0).length} ITEMS`} />
          {snapshot.staffLoans.filter((loan) => asCount(loan.overdue_days) > 0).map((loan) => (
            <View key={loan.id} style={styles.overdueRow}>
              <View style={styles.reservationBody}><Text style={styles.bookTitle}>{loan.title}</Text><Text style={styles.bookAuthor}>{loan.member_name} · {loan.member_no}</Text></View>
              <Text style={styles.errorText}>{loan.overdue_days}d</Text>
            </View>
          ))}
          {snapshot.staffLoans.filter((loan) => asCount(loan.overdue_days) > 0).length === 0 ? (
            <View style={styles.emptyCard}><Text style={styles.mutedText}>No overdue copies.</Text></View>
          ) : null}
          <SectionTitle title="Unpaid fines" action={`${activeFines.length} ITEMS`} />
          {activeFines.map((fine) => (
            <View key={fine.id} style={styles.fineCard}>
              <View style={styles.fineCopy}>
                <Text style={styles.bookTitle}>{fine.title}</Text>
                <Text style={styles.bookAuthor}>{fine.member_name} · {fine.member_no}</Text>
                <Text style={styles.fineNote}>{fine.reason}</Text>
              </View>
              <View style={styles.fineActions}>
                <Text style={styles.fineAmount}>{fine.amount}</Text>
                <Pressable accessibilityRole="button" onPress={() => markFineSettled(fine)} style={styles.settleButton}>
                  <Text style={styles.settleButtonText}>RECORD PAYMENT</Text>
                </Pressable>
              </View>
            </View>
          ))}
          {activeFines.length === 0 ? <Text style={styles.mutedText}>No unpaid fines are currently recorded.</Text> : null}
        </ScrollView>
      ) : null}

      <View style={styles.tabBar}>
        {tabs.map((item) => (
          <Pressable
            key={item}
            accessibilityRole="button"
            accessibilityState={{ selected: tab === item }}
            onPress={() => {
              setTab(item);
              if (item === 'My loans' && token) void loadSnapshot(token, apiBase);
            }}
            style={styles.tabItem}
          >
            <Text style={[styles.tabIcon, tab === item && styles.tabIconActive]}>
              {item === 'Catalog' ? '⌕' : item === 'My loans' ? '▤' : item === 'Circulation' ? '▣' : '◯'}
            </Text>
            <Text style={[styles.tabLabel, tab === item && styles.tabLabelActive]}>{item}</Text>
          </Pressable>
        ))}
      </View>

      <Modal visible={selectedBook !== null} animationType="slide" transparent onRequestClose={() => setSelectedBook(null)}>
        {selectedBook ? (
          <View style={styles.modalBackdrop}>
            <View style={styles.detailSheet}>
              <Pressable accessibilityLabel="Close book details" onPress={() => setSelectedBook(null)} style={styles.closeButton}><Text style={styles.closeButtonText}>×</Text></Pressable>
              <BookCover title={selectedBook.title} category={selectedBook.category} large />
              <Text style={styles.bookCategory}>{(selectedBook.category || 'GENERAL').toUpperCase()}</Text>
              <Text style={styles.detailTitle}>{selectedBook.title}</Text>
              <Text style={styles.detailAuthor}>{selectedBook.authors || 'Author not listed'}</Text>
              <Text style={styles.detailMeta}>
                {selectedBook.isbn ? `ISBN ${selectedBook.isbn}` : 'ISBN not listed'}
                {selectedBook.publication_year ? `  ·  ${selectedBook.publication_year}` : ''}
              </Text>
              <View style={styles.shelfNote}>
                <Text style={styles.shelfLabel}>COPY STATUS</Text>
                <Text style={styles.shelfValue}>
                  {asCount(selectedBook.available_copies)} available · {asCount(selectedBook.loaned_copies)} on loan
                </Text>
              </View>
              {selectedBook.publisher ? <Text style={styles.detailAuthor}>Publisher: {selectedBook.publisher}</Text> : null}
              {selectedBook.description ? <Text style={styles.description}>{selectedBook.description}</Text> : null}
              {Number(selectedBook.has_ebook) === 1 || selectedBook.has_ebook === true ? (
                <Pressable disabled={operationBusy} onPress={() => void openEbook(selectedBook)} style={styles.secondaryButton}>
                  <Text style={styles.secondaryButtonText}>READ PDF</Text>
                </Pressable>
              ) : null}
              {isStaff ? (
                <Text style={styles.staffHint}>Use Circulation to check out a physical copy to a member.</Text>
              ) : snapshot.loans.some((loan) => loan.book_id === selectedBook.id && !loan.return_date) ? (
                <Text style={styles.staffHint}>You already have this book checked out. Request its return from My loans.</Text>
              ) : asCount(selectedBook.available_copies) === 0 ? (
                <Pressable disabled={operationBusy} onPress={() => void reserveBook(selectedBook)} style={[styles.primaryButton, operationBusy && styles.disabledButton]}>
                  {operationBusy ? <ActivityIndicator color="#FFFFFF" /> : <Text style={styles.primaryButtonText}>JOIN RESERVATION QUEUE</Text>}
                </Pressable>
              ) : snapshot.circulationRequests.some((request) =>
                request.request_type === 'borrow' && request.book_id === selectedBook.id && request.status === 'pending',
              ) ? (
                <Text style={styles.staffHint}>Your borrow request is waiting for library staff.</Text>
              ) : (
                <Pressable
                  disabled={operationBusy}
                  onPress={() => void submitCirculationRequest('borrow', selectedBook.id, selectedBook.title)}
                  style={[styles.primaryButton, operationBusy && styles.disabledButton]}
                >
                  {operationBusy ? <ActivityIndicator color="#FFFFFF" /> : <Text style={styles.primaryButtonText}>REQUEST TO BORROW</Text>}
                </Pressable>
              )}
            </View>
          </View>
        ) : null}
      </Modal>
      <Modal visible={pdfReader !== null} animationType="slide" onRequestClose={() => setPdfReader(null)}>
        <SafeAreaView edges={['top', 'bottom']} style={styles.readerScreen}>
          <View style={styles.readerHeader}>
            <Pressable
              accessibilityLabel="Close PDF reader"
              onPress={() => setPdfReader(null)}
              style={styles.readerClose}
            >
              <Text style={styles.closeButtonText}>×</Text>
            </Pressable>
            <Text numberOfLines={1} style={styles.readerTitle}>{pdfReader?.title ?? 'PDF reader'}</Text>
            <View style={styles.readerHeaderSpacer} />
          </View>
          {pdfReader ? (
            <WebView
              accessibilityLabel={`PDF reader for ${pdfReader.title}`}
              source={{ uri: pdfReader.url }}
              startInLoadingState
              renderLoading={() => (
                <View style={styles.readerLoading}>
                  <ActivityIndicator color="#234F43" />
                  <Text style={styles.mutedText}>Loading your book…</Text>
                </View>
              )}
              onError={() => {
                setPdfReader(null);
                Alert.alert('Could not load PDF', 'The book could not be opened. Please try again while your loan is active.');
              }}
              style={styles.readerWebView}
            />
          ) : null}
        </SafeAreaView>
      </Modal>
      <Scanner visible={scannerFor !== null} onClose={() => setScannerFor(null)} onScan={handleScan} />
    </SafeAreaView>
  );
}

export default function App() {
  return (
    <SafeAreaProvider>
      <LibraryApp />
    </SafeAreaProvider>
  );
}

const styles = StyleSheet.create({
  safeArea: { flex: 1, backgroundColor: '#F8F8F4' },
  centered: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 13 },
  appHeader: { height: 68, paddingHorizontal: 22, flexDirection: 'row', alignItems: 'center', borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#E6E8E1' },
  brandRow: { flexDirection: 'row', alignItems: 'center', gap: 11, marginTop: 14, marginBottom: 28 },
  brandMark: { width: 36, height: 36, borderRadius: 11, backgroundColor: '#234F43', alignItems: 'center', justifyContent: 'center' },
  brandMarkText: { color: '#F8F8F4', fontFamily: 'Georgia', fontWeight: '700', fontSize: 22 },
  brandTextWrap: { marginLeft: 10, flex: 1 },
  brandName: { color: '#213D34', fontSize: 11, letterSpacing: 1.5, fontWeight: '800' },
  brandSubline: { color: '#7B847E', fontSize: 8, letterSpacing: 1.05, marginTop: 3 },
  refreshButton: { width: 37, height: 37, borderRadius: 19, borderWidth: 1, borderColor: '#E3E6DE', alignItems: 'center', justifyContent: 'center' },
  refreshIcon: { color: '#36584B', fontSize: 22 },
  notificationCount: { minWidth: 21, height: 21, borderRadius: 11, backgroundColor: '#E8EEE6', alignItems: 'center', justifyContent: 'center', marginLeft: 7 },
  notificationCountText: { color: '#315747', fontSize: 9, fontWeight: '800' },
  content: { paddingHorizontal: 23, paddingTop: 26, paddingBottom: 35 },
  eyebrow: { color: '#7A847D', fontSize: 9, letterSpacing: 1.65, fontWeight: '700' },
  pageTitle: { color: '#213D34', fontFamily: 'Georgia', fontSize: 37, lineHeight: 43, marginTop: 9 },
  pageSubtitle: { color: '#768079', fontSize: 13, lineHeight: 19, marginTop: 7, marginBottom: 22 },
  searchRow: { flexDirection: 'row', gap: 10, marginBottom: 27 },
  searchInput: { flex: 1, minHeight: 48, borderRadius: 11, borderWidth: 1, borderColor: '#E4E6DF', backgroundColor: '#FFFFFF', color: '#243D34', fontSize: 13, paddingHorizontal: 14 },
  scanButton: { width: 49, height: 49, backgroundColor: '#234F43', borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  scanIcon: { color: '#FFFFFF', fontSize: 22 },
  sectionHeading: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginTop: 4, marginBottom: 14 },
  sectionTitle: { color: '#263E35', fontFamily: 'Georgia', fontSize: 19 },
  sectionAction: { color: '#587364', fontSize: 9, letterSpacing: 1, fontWeight: '800' },
  bookRow: { minHeight: 105, flexDirection: 'row', alignItems: 'center', borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#E4E6DF', paddingVertical: 10 },
  cover: { width: 66, height: 86, borderRadius: 6, backgroundColor: '#DDE8DE', alignItems: 'center', justifyContent: 'center', padding: 7 },
  coverLarge: { width: 108, height: 138, marginBottom: 16 },
  coverInitials: { color: '#344B3F', fontFamily: 'Georgia', fontWeight: '700', fontSize: 19 },
  coverInitialsLarge: { fontSize: 31 },
  coverRule: { width: '70%', height: 1, backgroundColor: '#5D7164', opacity: 0.5, marginVertical: 6 },
  coverLabel: { color: '#40584A', fontSize: 7, lineHeight: 9, textAlign: 'center', fontWeight: '600' },
  bookInfo: { flex: 1, paddingLeft: 14, paddingRight: 6 },
  bookCategory: { color: '#718176', fontSize: 8, letterSpacing: 1, fontWeight: '800' },
  bookTitle: { color: '#293E35', fontFamily: 'Georgia', fontSize: 15, lineHeight: 20, marginTop: 5 },
  bookAuthor: { color: '#7B837E', fontSize: 11, marginTop: 4 },
  availability: { fontSize: 10, marginTop: 8, fontWeight: '600' },
  availableText: { color: '#426552' },
  unavailableText: { color: '#9A704D' },
  chevron: { color: '#98A098', fontSize: 23, paddingHorizontal: 2 },
  emptyCard: { backgroundColor: '#FFFFFF', borderRadius: 13, padding: 19, borderWidth: 1, borderColor: '#E9EBE5', marginBottom: 15 },
  cardTitle: { color: '#263E35', fontFamily: 'Georgia', fontSize: 17 },
  mutedText: { color: '#7B837E', fontSize: 12, lineHeight: 18, marginTop: 5 },
  errorBanner: { backgroundColor: '#F6E7DE', paddingHorizontal: 16, paddingVertical: 11 },
  errorBannerText: { color: '#854C36', fontSize: 11, lineHeight: 16 },
  tabBar: { minHeight: 64, borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: '#E2E5DE', backgroundColor: '#FFFFFF', flexDirection: 'row', justifyContent: 'space-around', alignItems: 'center' },
  tabItem: { flex: 1, alignItems: 'center', justifyContent: 'center', gap: 3, paddingVertical: 7 },
  tabIcon: { color: '#929A93', fontSize: 20, lineHeight: 22 },
  tabIconActive: { color: '#234F43' },
  tabLabel: { color: '#879089', fontSize: 9 },
  tabLabelActive: { color: '#234F43', fontWeight: '800' },
  summaryCard: { backgroundColor: '#E8EEE6', borderRadius: 14, padding: 16, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: 25 },
  summaryLabel: { color: '#718176', fontSize: 7, letterSpacing: 0.8, fontWeight: '800' },
  summaryValue: { color: '#234F43', fontFamily: 'Georgia', fontSize: 24, marginTop: 5 },
  summaryRule: { height: 35, width: 1, backgroundColor: '#CBD7CB' },
  dataCard: { backgroundColor: '#FFFFFF', borderRadius: 12, borderWidth: 1, borderColor: '#EAEBE6', padding: 10, flexDirection: 'row', alignItems: 'center', marginBottom: 10 },
  dataCardBody: { flex: 1, paddingHorizontal: 12 },
  dueLabel: { color: '#A46C45', fontSize: 8, letterSpacing: 0.8, fontWeight: '800', marginTop: 9 },
  errorText: { color: '#A34736' },
  reservationRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 13, borderBottomWidth: StyleSheet.hairlineWidth, borderColor: '#E4E6DF' },
  queueBadge: { width: 34, height: 34, borderRadius: 17, backgroundColor: '#E8EEE6', justifyContent: 'center', alignItems: 'center' },
  queueBadgeReady: { backgroundColor: '#D4E8D5' },
  queueBadgeText: { color: '#315747', fontSize: 10, fontWeight: '800' },
  reservationBody: { flex: 1, paddingLeft: 12 },
  requestRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#E4E6DF' },
  requestCard: { backgroundColor: '#FFFFFF', borderRadius: 12, borderWidth: 1, borderColor: '#EAEBE6', padding: 10, flexDirection: 'row', alignItems: 'center', marginBottom: 9 },
  requestButton: { backgroundColor: '#E8EEE6', borderRadius: 7, paddingHorizontal: 9, paddingVertical: 9, marginLeft: 6 },
  requestButtonText: { color: '#315747', fontSize: 8, letterSpacing: 0.4, fontWeight: '800' },
  requestHint: { flex: 1, marginTop: 0 },
  pendingBadge: { color: '#8B6545', fontSize: 8, letterSpacing: 0.4, fontWeight: '800', paddingHorizontal: 5 },
  ebookButton: { alignSelf: 'flex-start', backgroundColor: '#E8EEE6', borderRadius: 7, paddingHorizontal: 9, paddingVertical: 8, marginTop: 8 },
  ebookButtonText: { color: '#315747', fontSize: 8, letterSpacing: 0.5, fontWeight: '800' },
  cancelText: { color: '#A56C50', fontSize: 24, paddingHorizontal: 5 },
  memberCard: { backgroundColor: '#234F43', borderRadius: 16, padding: 21, marginTop: 7, marginBottom: 26 },
  memberLabel: { color: '#BDCCBE', fontSize: 8, letterSpacing: 1.2, fontWeight: '800' },
  memberName: { color: '#FFFFFF', fontFamily: 'Georgia', fontSize: 24, marginTop: 15 },
  memberNumber: { color: '#D7E0D6', fontSize: 9, letterSpacing: 0.6, marginTop: 7 },
  memberExpiry: { color: '#C8D4C9', fontSize: 8, letterSpacing: 0.7, marginTop: 8 },
  fineCard: { backgroundColor: '#FFFFFF', borderRadius: 12, borderWidth: 1, borderColor: '#E9EBE5', padding: 14, flexDirection: 'row', alignItems: 'center', marginBottom: 10 },
  fineCopy: { flex: 1 },
  fineActions: { alignItems: 'flex-end', marginLeft: 8 },
  fineNote: { color: '#9A704D', fontSize: 10, marginTop: 6 },
  fineAmount: { color: '#A46C45', fontFamily: 'Georgia', fontSize: 17, marginLeft: 10 },
  settleButton: { backgroundColor: '#E8EEE6', borderRadius: 6, marginTop: 7, paddingHorizontal: 7, paddingVertical: 6 },
  settleButtonText: { color: '#315747', fontSize: 7, letterSpacing: 0.4, fontWeight: '800' },
  notificationRow: { flexDirection: 'row', alignItems: 'flex-start', paddingVertical: 12, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#E4E6DF' },
  notificationDot: { width: 7, height: 7, borderRadius: 4, backgroundColor: '#C9D1C9', marginTop: 5 },
  notificationDotUnread: { backgroundColor: '#D69368' },
  notificationBody: { flex: 1, paddingLeft: 10 },
  notificationMessage: { color: '#394A40', fontSize: 12, lineHeight: 17 },
  signOutButton: { borderWidth: 1, borderColor: '#DDE4DC', borderRadius: 9, height: 45, alignItems: 'center', justifyContent: 'center', marginTop: 26 },
  signOutText: { color: '#426552', fontSize: 10, letterSpacing: 1, fontWeight: '800' },
  apiAddress: { color: '#A0A7A0', fontSize: 9, lineHeight: 14, marginTop: 13 },
  authPage: { flex: 1, paddingHorizontal: 23, paddingTop: 12 },
  authContent: { paddingBottom: 30 },
  authTitle: { color: '#213D34', fontFamily: 'Georgia', fontSize: 36, marginTop: 10 },
  authCard: { backgroundColor: '#FFFFFF', borderRadius: 15, borderWidth: 1, borderColor: '#E9EBE5', padding: 17, marginTop: 22, marginBottom: 15 },
  inputLabel: { color: '#718176', fontSize: 8, letterSpacing: 1, fontWeight: '800', marginTop: 14, marginBottom: 7 },
  textInput: { minHeight: 45, backgroundColor: '#FBFCF9', borderWidth: 1, borderColor: '#E4E6DF', borderRadius: 9, color: '#293E35', fontSize: 12, paddingHorizontal: 12 },
  passwordInputRow: { minHeight: 45, flexDirection: 'row', alignItems: 'center', backgroundColor: '#FBFCF9', borderWidth: 1, borderColor: '#E4E6DF', borderRadius: 9 },
  passwordTextInput: { flex: 1, minHeight: 43, color: '#293E35', fontSize: 12, paddingHorizontal: 12 },
  passwordToggle: { minHeight: 43, justifyContent: 'center', paddingHorizontal: 12 },
  passwordToggleText: { color: '#587364', fontSize: 9, letterSpacing: 0.6, fontWeight: '800' },
  authError: { color: '#A34736', fontSize: 11, lineHeight: 16, marginTop: 12 },
  primaryButton: { minHeight: 47, backgroundColor: '#234F43', borderRadius: 10, alignItems: 'center', justifyContent: 'center', marginTop: 15, marginBottom: 7, paddingHorizontal: 13 },
  primaryButtonText: { color: '#FFFFFF', fontSize: 9, letterSpacing: 1, fontWeight: '800' },
  disabledButton: { opacity: 0.6 },
  authSwitch: { color: '#426552', textAlign: 'center', fontSize: 11, fontWeight: '700', paddingVertical: 12 },
  scannerScreen: { flex: 1, backgroundColor: '#14221C', alignItems: 'center', justifyContent: 'center' },
  cameraNotice: { padding: 28, alignItems: 'center' },
  scannerHeader: { position: 'absolute', top: 54, left: 22, right: 22, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' },
  scannerClose: { width: 38, height: 38, borderRadius: 19, backgroundColor: 'rgba(0,0,0,0.35)', alignItems: 'center', justifyContent: 'center' },
  scannerCloseText: { color: '#FFFFFF', fontSize: 25, lineHeight: 28 },
  scannerTitle: { color: '#FFFFFF', fontSize: 10, letterSpacing: 1.6, fontWeight: '800' },
  scannerSpacer: { width: 38 },
  scanFrame: { width: 270, height: 165, borderColor: '#FFFFFF', borderWidth: 2, borderRadius: 14, overflow: 'hidden', justifyContent: 'center' },
  scanLine: { height: 1, width: '100%', backgroundColor: '#E7B980' },
  scannerHint: { position: 'absolute', bottom: 85, color: '#FFFFFF', fontSize: 11, textAlign: 'center', paddingHorizontal: 20 },
  textInputInline: { flex: 1, minHeight: 44, backgroundColor: '#FBFCF9', borderWidth: 1, borderColor: '#E4E6DF', borderRadius: 9, color: '#293E35', fontSize: 12, paddingHorizontal: 12 },
  scanInputRow: { flexDirection: 'row', gap: 8 },
  inlineScanButton: { width: 45, height: 44, borderRadius: 9, backgroundColor: '#E8EEE6', alignItems: 'center', justifyContent: 'center' },
  inlineScanText: { color: '#315747', fontSize: 19 },
  secondaryButton: { minHeight: 45, borderWidth: 1, borderColor: '#B9C9BC', borderRadius: 10, alignItems: 'center', justifyContent: 'center', marginVertical: 13 },
  secondaryButtonText: { color: '#315747', fontSize: 9, letterSpacing: 1, fontWeight: '800' },
  overdueRow: { minHeight: 53, flexDirection: 'row', alignItems: 'center', borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#E4E6DF' },
  modalBackdrop: { flex: 1, backgroundColor: 'rgba(15,32,26,0.42)', justifyContent: 'flex-end' },
  detailSheet: { backgroundColor: '#F8F8F4', borderTopLeftRadius: 24, borderTopRightRadius: 24, paddingHorizontal: 25, paddingTop: 25, paddingBottom: 30, alignItems: 'center', maxHeight: '94%' },
  readerScreen: { flex: 1, backgroundColor: '#F8F8F4' },
  readerHeader: { minHeight: 60, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: 18, borderBottomWidth: StyleSheet.hairlineWidth, borderBottomColor: '#E2E5DE' },
  readerClose: { width: 36, height: 36, borderRadius: 18, backgroundColor: '#E9ECE6', alignItems: 'center', justifyContent: 'center' },
  readerTitle: { flex: 1, color: '#263E35', fontFamily: 'Georgia', fontSize: 17, textAlign: 'center', marginHorizontal: 12 },
  readerHeaderSpacer: { width: 36 },
  readerWebView: { flex: 1, backgroundColor: '#F8F8F4' },
  readerLoading: { position: 'absolute', top: 0, right: 0, bottom: 0, left: 0, alignItems: 'center', justifyContent: 'center', backgroundColor: '#F8F8F4' },
  closeButton: { position: 'absolute', right: 20, top: 15, zIndex: 1, width: 34, height: 34, borderRadius: 17, backgroundColor: '#E9ECE6', alignItems: 'center', justifyContent: 'center' },
  closeButtonText: { color: '#40584A', fontSize: 24, lineHeight: 26 },
  detailTitle: { color: '#263E35', fontFamily: 'Georgia', textAlign: 'center', fontSize: 23, marginTop: 7 },
  detailAuthor: { color: '#79827B', fontSize: 12, textAlign: 'center', marginTop: 6 },
  detailMeta: { color: '#66756B', fontSize: 10, marginTop: 10 },
  shelfNote: { width: '100%', flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', backgroundColor: '#EAEFE8', borderRadius: 10, padding: 13, marginTop: 17 },
  shelfLabel: { color: '#6F7D72', fontSize: 8, letterSpacing: 0.8, fontWeight: '800' },
  shelfValue: { color: '#315747', fontSize: 10, fontWeight: '800' },
  description: { color: '#67736B', textAlign: 'center', fontSize: 11, lineHeight: 17, marginTop: 13 },
  staffHint: { color: '#718176', textAlign: 'center', fontSize: 11, lineHeight: 16, marginTop: 17 },
});
