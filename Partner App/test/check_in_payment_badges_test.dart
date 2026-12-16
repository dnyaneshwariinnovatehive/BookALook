import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:partner_app/screens/check_in_confirm_sheet.dart';
import 'package:partner_app/services/check_in_api.dart';
import 'package:partner_app/theme/app_theme.dart';

void main() {
  Future<void> pumpCheckIn(
    WidgetTester tester,
    double onlinePaid,
    double balance,
  ) {
    return tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.lightTheme,
        home: Scaffold(
          body: CheckInConfirmSheet(
            salonId: 'salon',
            qrToken: 'test-qr',
            target: CheckInTarget.fromJson({
              'appointment': {'id': 'appointment', 'status': 'scheduled'},
              'bill': {'online_paid': onlinePaid, 'balance_due': balance},
            }),
          ),
        ),
      ),
    );
  }

  Finder chipWith(String prefix) => find.ancestor(
    of: find.textContaining(prefix),
    matching: find.byType(Chip),
  );

  testWidgets(
    'a partial online payment shows green paid and orange balance badges',
    (tester) async {
      await pumpCheckIn(tester, 300, 700);

      expect(
        tester.widget<Chip>(chipWith('Paid online')).backgroundColor,
        AppTheme.lightSuccessBg,
      );
      expect(
        tester.widget<Chip>(chipWith('Balance due at salon')).backgroundColor,
        AppTheme.lightWarningBg,
      );
    },
  );

  testWidgets('a pay-at-salon booking shows only the orange payment badge', (
    tester,
  ) async {
    await pumpCheckIn(tester, 0, 1000);

    expect(chipWith('Paid online'), findsNothing);
    expect(
      tester.widget<Chip>(chipWith('Pay at salon')).backgroundColor,
      AppTheme.lightWarningBg,
    );
  });
}
