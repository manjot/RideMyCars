import 'package:flutter/material.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:provider/provider.dart';
import 'core/constants/app_colors.dart';
import 'core/services/local_notification_service.dart';
import 'core/services/sound_service.dart';
import 'core/storage/token_storage.dart';
import 'providers/auth_provider.dart';
import 'providers/country_provider.dart';
import 'providers/driver_provider.dart';
import 'providers/notification_provider.dart';
import 'screens/notifications/notifications_screen.dart';
import 'screens/splash_screen.dart';

final GlobalKey<NavigatorState> driverNavigatorKey = GlobalKey<NavigatorState>();

@pragma('vm:entry-point')
Future<void> _firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  WidgetsFlutterBinding.ensureInitialized();
  try {
    await Firebase.initializeApp();
  } catch (_) {}
  debugPrint('[Driver FCM Background] Handling background message: ${message.messageId}');
  try {
    await LocalNotificationService.instance.initialize();
    final switchStates = await TokenStorage.getDriverSwitchStates();
    LocalNotificationService.instance.isDriverSwitchOnline = switchStates['isDriverOnline'] ?? false;
    LocalNotificationService.instance.isActiveChauffeurSwitchOnline = switchStates['isChauffeurOnline'] ?? false;

    final type = (message.data['type'] ?? '').toString().toLowerCase();
    final targetRole = (message.data['target_role'] ?? '').toString().toLowerCase();
    if (targetRole == 'rider') return;

    final title = message.notification?.title ??
        message.data['title'] ??
        (LocalNotificationService.instance.isOrderAlertType(type)
            ? '🚨 New Ride Order Request!'
            : 'RideMyCars Driver Notice');
    final body = message.notification?.body ??
        message.data['message'] ??
        message.data['body'] ??
        'You have a new update.';

    if (LocalNotificationService.instance.isOrderAlertType(type, title: title)) {
      if (!LocalNotificationService.instance.isOrderTypeAllowed(type, title: title)) {
        debugPrint('[Driver FCM Background] Suppressed order notification ($type) because corresponding switch is OFF');
        return;
      }

      final orderId = message.data['ride_id'] ??
          message.data['booking_id'] ??
          message.data['delivery_id'] ??
          message.messageId ??
          (DateTime.now().millisecondsSinceEpoch ~/ 1000);

      await LocalNotificationService.instance.showIncomingOrderAlert(
        title: title,
        body: body,
        orderKey: '${type}_$orderId',
        forceRefresh: true,
      );
      await SoundService.instance.startIncomingOrderRingtone(
        orderType: type.isNotEmpty ? type : 'ride',
        orderId: orderId,
        title: title,
        body: body,
      );
    } else if (type == 'ride_cancelled' || type == 'delivery_cancelled' || type == 'cancelled') {
      await LocalNotificationService.instance.cancelIncomingOrderAlert();
      await SoundService.instance.stopRingtone();
      await LocalNotificationService.instance.showAnnouncementNotification(
        id: DateTime.now().millisecondsSinceEpoch ~/ 1000,
        title: title,
        body: body,
        payload: '/notifications',
        force: true,
      );
    } else {
      // Admin broadcasts, support ticket replies, vehicle category updates — deliver even when offline without alarm ringtone
      await LocalNotificationService.instance.showAnnouncementNotification(
        id: DateTime.now().millisecondsSinceEpoch ~/ 1000,
        title: title,
        body: body,
        payload: '/notifications',
        force: true,
      );
    }
  } catch (e) {
    debugPrint('[Driver FCM Background] Error displaying notification: $e');
  }
}

void main() async {
  WidgetsFlutterBinding.ensureInitialized();
  try {
    await Firebase.initializeApp();
    FirebaseMessaging.onBackgroundMessage(_firebaseMessagingBackgroundHandler);
  } catch (e) {
    debugPrint('Firebase init: $e');
  }
  try {
    void openNotifications(String? payload) {
      if (payload == '/notifications') {
        driverNavigatorKey.currentState?.push(
          MaterialPageRoute(builder: (_) => const NotificationsScreen()),
        );
      }
    }
    LocalNotificationService.instance.onNotificationTap = openNotifications;
    await LocalNotificationService.instance.initialize(onSelectNotification: openNotifications);
    // Proactively register or update device FCM token
    LocalNotificationService.instance.syncFcmToken();
  } catch (e) {
    debugPrint('LocalNotificationService init error: $e');
  }
  runApp(const RideMyCarsDriverApp());
}

class RideMyCarsDriverApp extends StatelessWidget {
  const RideMyCarsDriverApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MultiProvider(
      providers: [
        ChangeNotifierProvider(create: (_) => CountryProvider()),
        ChangeNotifierProvider(create: (_) => AuthProvider()),
        ChangeNotifierProvider(create: (_) => DriverProvider()),
        ChangeNotifierProvider(create: (_) => NotificationProvider()),
      ],
      child: MaterialApp(
        navigatorKey: driverNavigatorKey,
        title: 'Driver Partner',
        debugShowCheckedModeBanner: false,
        theme: ThemeData(
          brightness: Brightness.dark,
          scaffoldBackgroundColor: AppColors.backgroundDark,
          primaryColor: AppColors.primary,
          colorScheme: const ColorScheme.dark(
            primary: AppColors.primary,
            secondary: AppColors.primaryDark,
            surface: AppColors.surfaceDark,
            error: AppColors.danger,
          ),
          useMaterial3: true,
          fontFamily: 'Inter',
        ),
        home: const SplashScreen(),
      ),
    );
  }
}
