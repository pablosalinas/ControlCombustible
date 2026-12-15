import 'package:google_mlkit_text_recognition/google_mlkit_text_recognition.dart';
import 'package:image_picker/image_picker.dart';

class DetectedStation {
  final String nombre;
  final String marca;
  final String cif;
  final String direccion;
  final String localidad;

  DetectedStation({
    required this.nombre,
    this.marca = '',
    this.cif = '',
    this.direccion = '',
    this.localidad = '',
  });
}

class TicketScanResult {
  final String? fecha;
  final double? litros;
  final double? precioLitro;
  final double? importeTotal;
  final DetectedStation? estacion;
  final String? imagePath;
  final String rawText;
  final bool isReliable;
  final int confidencePct;

  TicketScanResult({
    this.fecha,
    this.litros,
    this.precioLitro,
    this.importeTotal,
    this.estacion,
    this.imagePath,
    required this.rawText,
    this.isReliable = false,
    this.confidencePct = 0,
  });
}

class OdometerScanResult {
  final double? km;
  final String? imagePath;
  final String rawText;
  final bool isReliable;
  final int confidencePct;

  OdometerScanResult({
    this.km,
    this.imagePath,
    this.rawText = '',
    this.isReliable = false,
    this.confidencePct = 0,
  });
}

class OcrService {
  final ImagePicker _picker = ImagePicker();

  /// Captura una fotografía o imagen de un ticket/factura de combustible
  /// y extrae automáticamente Fecha, Litros, Precio/L e Importe Total.
  Future<TicketScanResult?> scanFuelTicket({ImageSource source = ImageSource.camera}) async {
    final XFile? image = await _picker.pickImage(source: source, imageQuality: 90);
    if (image == null) return null;
    return processFuelTicketImage(image.path);
  }

  /// Procesa (o reprocesa) una imagen existente de ticket/factura de combustible.
  Future<TicketScanResult> processFuelTicketImage(String imagePath) async {
    final inputImage = InputImage.fromFilePath(imagePath);
    final recognizer = TextRecognizer(script: TextRecognitionScript.latin);

    try {
      final RecognizedText recognized = await recognizer.processImage(inputImage);
      final String reconstructed = _reconstructLogicalText(recognized);
      final String rawText = reconstructed.isNotEmpty ? reconstructed : recognized.text;
      // Normalizar espacios alrededor de comas/puntos decimales (ej. "35. 31" -> "35.31"), apóstrofos y marcas de agua al final (ej. "80.00S" -> "80.00")
      final String text = rawText
          .replaceAllMapped(RegExp(r"(\d)\s*([,\.'’])\s*(\d)"), (m) => '${m.group(1)}${m.group(2)}${m.group(3)}')
          .replaceAllMapped(RegExp(r"(\d)['’](\d)"), (m) => '${m.group(1)}.${m.group(2)}')
          .replaceAllMapped(RegExp(r'(\d+[,\.]\d{2,3})[€$£S](?=\s|$)'), (m) => m.group(1)!);

      // 1. Extraer Fecha (priorizando años de 4 dígitos 20xx y línea FECHA, evitando VENCIMIENTO)
      String? detectedDate;
      final date4Reg = RegExp(r'(\d{2})\s*[\/\-\.]\s*(\d{2})\s*[\/\-\.]\s*(20\d{2})');
      final date2Reg = RegExp(r'(\d{2})\s*[\/\-\.]\s*(\d{2})\s*[\/\-\.]\s*(\d{2})\b');
      final dateReg = RegExp(r'(\d{2})\s*[\/\-\.]\s*(\d{2})\s*[\/\-\.]\s*(20\d{2}|\d{2})');
      final allLines = text.split(RegExp(r'\r?\n')).map((l) => l.trim()).where((l) => l.isNotEmpty).toList();
      RegExpMatch? dateMatch;
      for (final l in allLines) {
        if (RegExp(r'\bFECHA\b', caseSensitive: false).hasMatch(l) &&
            !RegExp(r'VENCIMIENTO', caseSensitive: false).hasMatch(l)) {
          dateMatch = date4Reg.firstMatch(l);
          if (dateMatch != null) break;
        }
      }
      dateMatch ??= date4Reg.firstMatch(text);
      if (dateMatch == null) {
        for (final l in allLines) {
          if (RegExp(r'\bFECHA\b', caseSensitive: false).hasMatch(l) &&
              !RegExp(r'VENCIMIENTO', caseSensitive: false).hasMatch(l)) {
            dateMatch = date2Reg.firstMatch(l);
            if (dateMatch != null) break;
          }
        }
        dateMatch ??= date2Reg.firstMatch(text);
      }
      if (dateMatch != null) {
        final dd = dateMatch.group(1)!;
        final mm = dateMatch.group(2)!;
        var yyyy = dateMatch.group(3)!;
        if (yyyy.length == 2) yyyy = '20$yyyy';
        detectedDate = '$yyyy-$mm-$dd';
      }

      // 2. Detectar Importe Total por palabras clave (ignorando preautorizaciones, diferencias, base imponible y total sin IVA)
      double? hintImporte;
      final numReg = RegExp(r'(\d{1,4}[,\.]\d{1,3})');
      final totalKeyRe = RegExp(
        r'\b(IMPORTE\s*SUMINISTRADO|TOTAL\s*EUROS|TOTAL\s*FACTURA|TOTAL\s*A?\s*PAGAR|IMPORTE\s*TOTAL|TOTAL\s*COBRADO|IMPORTE\s*PAGADO|IMPORTE\s*CONFIRMADO|TOTAL\s*TICKET|TOTAL)\b|^IMPORTE\b',
        caseSensitive: false,
      );
      final payKeyRe = RegExp(r'\b(PAGO\s*CON\s*TARJETA|EFECTIVO|CONTADO)\b', caseSensitive: false);
      final excludeAmtRe = RegExp(
        r'\b(PREAUTORIZ|PREDETERM|DIFERENCIA|BASE|SIN\s*IVA|S\/IVA|CUOTA|ESTATALES|ENTREGADO|CAMBIO)\b',
        caseSensitive: false,
      );

      for (int i = 0; i < allLines.length; i++) {
        final l = allLines[i];
        if (excludeAmtRe.hasMatch(l)) continue;
        if (totalKeyRe.hasMatch(l)) {
          var ms = numReg.allMatches(l).toList();
          if (ms.isEmpty && i + 1 < allLines.length && !excludeAmtRe.hasMatch(allLines[i + 1])) {
            ms = numReg.allMatches(allLines[i + 1]).toList();
          }
          if (ms.isNotEmpty) {
            final v = double.tryParse((ms.last.group(1) ?? '').replaceAll(',', '.'));
            if (v != null && v > 0 && v < 1000) {
              hintImporte = v;
              break;
            }
          }
        }
      }
      if (hintImporte == null) {
        for (final l in allLines) {
          if (excludeAmtRe.hasMatch(l)) continue;
          if (payKeyRe.hasMatch(l)) {
            final ms = numReg.allMatches(l).toList();
            if (ms.isNotEmpty) {
              final v = double.tryParse((ms.last.group(1) ?? '').replaceAll(',', '.'));
              if (v != null && v > 0 && v < 1000) {
                hintImporte = v;
                break;
              }
            }
          }
        }
      }

      // 3. Extraer números decimales (y enteros de cantidad si no son metadatos), filtrando líneas fiscales/ruido
      final ignoredRe = RegExp(
        r'\b(BASE\s*IMPONIBLE|TOTAL\s*SIN\s*IVA|SIN\s*IVA|CUOTA\s*IVA|IVA\s*\d|ESTATALES|AUTONOMIC|IMPUESTO|EUX1000|TURNO|TELF|N\.?I\.?F|C\.?I\.?F|KM\.?\s*\d|PREAUTORIZ|PREDETERM|DIFERENCIA|OPERACI[ÓO]N|CONCESI[ÓO]N|TERMINAL|NUM\.?\s*TICKET|NUM\.?\s*AUT|DOCUMENTO|HORA|COMERCIO|PEDIDO|ENTREGADO|CAMBIO)\b',
        caseSensitive: false,
      );
      final hardIgnoreRe = RegExp(r'\b(PREAUTORIZ|PREDETERM|DIFERENCIA|N\.?I\.?F|C\.?I\.?F|SIN\s*IVA)\b', caseSensitive: false);

      final List<double> priceCandidates = [];
      List<double> extractCandidates(List<String> srcLines, bool applyFilter) {
        final List<double> list = [];
        for (final line in srcLines) {
          if (hardIgnoreRe.hasMatch(line)) continue;
          if (applyFilter && ignoredRe.hasMatch(line)) continue;
          for (final m in numReg.allMatches(line)) {
            final val = double.tryParse((m.group(1) ?? '').replaceAll(',', '.'));
            if (val != null && val > 0 && val < 1000) {
              list.add(val);
              if (val >= 0.75 && val <= 3.00) {
                priceCandidates.add(val);
              }
              if (val >= 75 && val <= 300) {
                final p = double.parse((val / 100).toStringAsFixed(4));
                list.add(p);
                priceCandidates.add(p);
              }
            }
          }
          for (final m in RegExp(r'\b(1\d{3}|2\d{3})\b').allMatches(line)) {
            final p = int.parse(m.group(1)!) / 1000.0;
            if (p >= 0.80 && p <= 2.999) priceCandidates.add(p);
          }
          for (final m in RegExp(r'\b([12])\s+(\d{3})\b').allMatches(line)) {
            final p = double.tryParse('${m.group(1)}.${m.group(2)}');
            if (p != null && p >= 0.80 && p <= 2.999) priceCandidates.add(p);
          }
          if (RegExp(r'\b(LITROS|CANT|IMPORTE|SUMINISTRADO|TOTAL)\b', caseSensitive: false).hasMatch(line) ||
              RegExp(r'^\d{2}\s+\d{2}$').hasMatch(line)) {
            for (final m in RegExp(r'\b(\d{2,3})\s+(\d{2})\b').allMatches(line)) {
              final v = double.tryParse('${m.group(1)}.${m.group(2)}');
              if (v != null && v >= 2 && v <= 500) list.add(v);
            }
          }
          // También aceptar enteros 2..500 como posibles litros si no es fecha/código postal/surtidor
          if (applyFilter && !RegExp(r'(SURT|POL|N\.|CP|HORA|FECHA)', caseSensitive: false).hasMatch(line)) {
            final cleanedLine = line.replaceAll(dateReg, ' ').replaceAll(RegExp(r'\b\d{1,2}\/\d\b'), ' ').replaceAll(numReg, ' ');
            for (final m in RegExp(r'\b(\d{1,3})\b').allMatches(cleanedLine)) {
              final val = double.tryParse(m.group(1) ?? '');
              if (val != null && val >= 2 && val <= 500) {
                list.add(val);
              }
            }
          }
        }
        return list;
      }

      double? precioLitro;
      double? importeTotal;
      double? litros;

      void findBestTriplet(List<double> cands, List<double> rawPrices) {
        final prices = rawPrices.where((d) => d >= 0.75 && d <= 3.00).toList();
        final others = cands.where((d) => d > 2.50 && d <= 500.0).toList();
        double bestScore = -999999;

        for (final p in prices) {
          for (final l in others) {
            for (final imp in others) {
              if (l == imp) continue;
              if (p < 1.05 ? imp <= l * 0.5 : imp <= l) continue;
              final diff = (l * p - imp).abs();
              final tol = (imp * 0.006) > 0.08 ? (imp * 0.006) : 0.08;
              if (diff <= tol) {
                double score = 100 - diff * 100;
                if (hintImporte != null && (imp - hintImporte).abs() < 0.05) {
                  score += 80;
                }
                if ((imp - 100.0).abs() < 0.01 && (hintImporte == null || (hintImporte - 100.0).abs() >= 0.05)) {
                  score -= 45;
                }
                if (score > bestScore) {
                  bestScore = score;
                  precioLitro = p;
                  litros = l;
                  importeTotal = imp;
                }
              }
            }
          }
        }
      }

      final filteredCands = extractCandidates(allLines, true);
      // Si el ticket desglosa Base + IVA (ej. "Total sin iva 74,38" + "Iva 15,62" = 90,00), añadir la suma como candidato de total
      double? baseSinIva;
      double? cuotaIva;
      for (final l in allLines) {
        if (RegExp(r'\b(TOTAL\s*SIN\s*IVA|BASE\s*IMPONIBLE)\b', caseSensitive: false).hasMatch(l)) {
          final ms = numReg.allMatches(l).toList();
          if (ms.isNotEmpty) baseSinIva = double.tryParse((ms.last.group(1) ?? '').replaceAll(',', '.'));
        } else if (RegExp(r'\b(IVA|CUOTA)\b', caseSensitive: false).hasMatch(l) && !RegExp(r'SIN\s*IVA', caseSensitive: false).hasMatch(l)) {
          final ms = numReg.allMatches(l).toList();
          if (ms.isNotEmpty) cuotaIva = double.tryParse((ms.last.group(1) ?? '').replaceAll(',', '.'));
        }
      }
      if (baseSinIva != null && cuotaIva != null && baseSinIva > 0 && cuotaIva > 0) {
        final sumTotal = double.parse((baseSinIva + cuotaIva).toStringAsFixed(2));
        filteredCands.add(sumTotal);
        hintImporte ??= sumTotal;
      }

      findBestTriplet(filteredCands, priceCandidates);

      // Fallback sin filtro de líneas si ML Kit agrupó Base/IVA en la misma línea que Litros/Precio
      if (importeTotal == null) {
        final allCands = extractCandidates(allLines, false);
        if (baseSinIva != null && cuotaIva != null) {
          allCands.add(double.parse((baseSinIva + cuotaIva).toStringAsFixed(2)));
        }
        findBestTriplet(allCands, priceCandidates);

        if (importeTotal == null) {
          final prices = priceCandidates.where((d) => d >= 0.75 && d <= 3.00).toList();
          final litCands = filteredCands.where((d) => d >= 2.0 && d <= 200.0).toList();
          if (prices.isNotEmpty && litCands.isNotEmpty && hintImporte == null) {
            precioLitro = prices.first;
            litros = litCands.firstWhere((l) => l != precioLitro, orElse: () => litCands.first);
            importeTotal = double.parse((litros! * precioLitro!).toStringAsFixed(2));
          } else {
            final allPrices = priceCandidates.where((d) => d >= 0.75 && d <= 3.00).toList();
            final larger = allCands.where((d) => d > 3.0 && d <= 500.0).toList()..sort((a, b) => b.compareTo(a));
            if (allPrices.isNotEmpty) {
              precioLitro = allPrices.first;
              if (hintImporte != null) {
                importeTotal = hintImporte;
                litros = double.parse((importeTotal! / precioLitro!).toStringAsFixed(2));
              } else if (larger.length >= 2) {
                importeTotal = larger[0];
                litros = larger[1];
              } else if (larger.length == 1 && precioLitro! > 0) {
                importeTotal = larger[0];
                litros = double.parse((importeTotal! / precioLitro!).toStringAsFixed(2));
              }
            } else if (hintImporte != null) {
              importeTotal = hintImporte;
            }
          }
        }
      }

      final DetectedStation? detectedStation = _extractStationFromText(text);

      bool reliable = false;
      int confPct = 55;
      if (litros != null && precioLitro != null && importeTotal != null && litros! > 0 && precioLitro! > 0) {
        final diff = (litros! * precioLitro! - importeTotal!).abs();
        final tol = (importeTotal! * 0.005) > 0.05 ? (importeTotal! * 0.005) : 0.05;
        if (diff <= tol && detectedDate != null) {
          reliable = true;
          confPct = diff <= 0.02 ? 98 : 95;
        } else if (diff <= tol) {
          confPct = 88;
        } else {
          confPct = 70;
        }
      }

      return TicketScanResult(
        fecha: detectedDate,
        litros: litros,
        precioLitro: precioLitro,
        importeTotal: importeTotal,
        estacion: detectedStation,
        imagePath: imagePath,
        rawText: text,
        isReliable: reliable,
        confidencePct: confPct,
      );
    } finally {
      await recognizer.close();
    }
  }

  /// Reconstruye las líneas lógicas del ticket usando boundingBox para unir columnas
  /// separadas (ej. etiqueta a la izquierda y valor a la derecha) y soportar tickets rotados 90°/270°.
  String _reconstructLogicalText(RecognizedText recognized) {
    final lines = <TextLine>[];
    for (final block in recognized.blocks) {
      for (final line in block.lines) {
        if (line.text.trim().isNotEmpty) {
          lines.add(line);
        }
      }
    }
    if (lines.isEmpty) return '';

    int verticalCount = 0;
    double angleSum = 0;
    int angleCount = 0;
    double thicknessSum = 0;

    for (final l in lines) {
      final r = l.boundingBox;
      if (r.height > r.width * 1.35) verticalCount++;
      if (l.angle != null) {
        angleSum += l.angle!;
        angleCount++;
      }
      thicknessSum += (r.height < r.width ? r.height : r.width);
    }

    final double avgThickness = (thicknessSum / lines.length).clamp(8.0, 80.0);
    final double rowTol = avgThickness * 0.65;
    final bool isVertical = verticalCount > lines.length * 0.4;
    final double avgAngle = angleCount > 0 ? angleSum / angleCount : 0.0;

    // 0: normal, 1: rotado ~90° antihorario (texto de abajo a arriba), 2: rotado ~90° horario
    int mode = 0;
    if (isVertical || avgAngle.abs() > 45) {
      mode = avgAngle > 45 ? 2 : 1;
    }

    // Proyectar cada línea en (rowCoord, colCoord) según la orientación detectada
    final items = lines.map((l) {
      final c = l.boundingBox.center;
      if (mode == 1) {
        // Rotado 90° antihorario: las filas avanzan de izquierda a derecha (dx), columnas de abajo a arriba (-dy)
        return (row: c.dx, col: -c.dy, text: l.text.trim());
      } else if (mode == 2) {
        // Rotado 90° horario: las filas avanzan de derecha a izquierda (-dx), columnas de arriba a abajo (dy)
        return (row: -c.dx, col: c.dy, text: l.text.trim());
      }
      return (row: c.dy, col: c.dx, text: l.text.trim());
    }).toList();

    items.sort((a, b) => a.row.compareTo(b.row));

    final List<List<({double row, double col, String text})>> groupedRows = [];
    for (final item in items) {
      if (groupedRows.isEmpty || (item.row - groupedRows.last.first.row).abs() > rowTol) {
        groupedRows.add([item]);
      } else {
        groupedRows.last.add(item);
      }
    }

    final buffer = StringBuffer();
    for (final row in groupedRows) {
      row.sort((a, b) => a.col.compareTo(b.col));
      buffer.writeln(row.map((e) => e.text).join('   '));
    }
    return buffer.toString().trim();
  }

  DetectedStation? _extractStationFromText(String text) {
    final rawLines = text
        .split(RegExp(r'\r?\n'))
        .map((l) => l.trim())
        .where((l) => l.isNotEmpty)
        .toList();
    if (rawLines.isEmpty) return null;

    int stopIdx = rawLines.indexWhere(
      (l) =>
          RegExp(r'^CLIENTE\b', caseSensitive: false).hasMatch(l) ||
          RegExp(r'\b(ARTICULO|PRODUCTO|CANTIDAD|DESCRIPCI[ÓO]N)\b', caseSensitive: false).hasMatch(l),
    );
    final headerLines = stopIdx > 0
        ? rawLines.sublist(0, stopIdx)
        : rawLines.sublist(0, rawLines.length > 18 ? 18 : rawLines.length);

    String nombre = '';
    final brandRe = RegExp(
      r'\b(E\.?[ \t]*S\.?[ \t]+[A-ZÁÉÍÓÚÑ0-9\.\,\- \t]{3,45}|ESTACI[ÓO]N[ \t]+DE[ \t]+SERVICIO[ \t]+[A-ZÁÉÍÓÚÑ0-9\.\,\- \t]{3,45}|JPG\s*PETROL|CRED\s*SAN\s*GINES|COOP\.?\s*COSECHEROS(?:\s+DE\s+MORATALLA)?|SOMARES(?:\s*,?\s*S\.?L\.?)?|REPSOL|CEPSA|BP|GALP|SHELL|PLENOIL|BALLENOIL|PETROPRIX|MOEVE|AVIA|ALCAMPO|CARREFOUR|BONAREA|Q8|TAMOIL)',
      caseSensitive: false,
    );

    for (int i = 0; i < headerLines.length; i++) {
      final l = headerLines[i];
      final m = brandRe.firstMatch(l);
      if (m != null) {
        nombre = (m.group(1) ?? '').replaceAll(RegExp(r'\s+'), ' ').trim();
        if (RegExp(r'^COOP\.?\s*COSECHEROS$', caseSensitive: false).hasMatch(nombre) &&
            i + 1 < headerLines.length &&
            RegExp(r'^DE\s+MORATALLA$', caseSensitive: false).hasMatch(headerLines[i + 1])) {
          nombre = '$nombre ${headerLines[i + 1].trim()}';
        }
        nombre = nombre.replaceAll(RegExp(r'\s+Inv\.?Des\.?.*$', caseSensitive: false), '').trim();
        break;
      }
    }
    if (nombre.isEmpty) {
      for (int i = 0; i < headerLines.length; i++) {
        final l = headerLines[i];
        if (l.length >= 4 &&
            RegExp(r'[A-Za-zÁÉÍÓÚÑáéíóúñ]{4,}').hasMatch(l) &&
            !RegExp(r'^(FACTURA|NUM\.|N\.?\s*\d+|FECHA|EMISOR|PAG|ALBARAN|SOLRED)$', caseSensitive: false).hasMatch(l) &&
            !RegExp(r'^\d+$').hasMatch(l)) {
          nombre = l;
          if (i + 1 < headerLines.length && RegExp(r'^DE\s+[A-ZÁÉÍÓÚÑ]{3,}', caseSensitive: false).hasMatch(headerLines[i + 1])) {
            nombre = '$nombre ${headerLines[i + 1].trim()}';
          }
          break;
        }
      }
    }

    final headerBlock = headerLines.join('\n');
    String cif = '';
    final cifMatch = RegExp(r'\b([A-Z]\-?\d{8}|[A-Z]\d{7}[A-Z])\b').firstMatch(headerBlock);
    if (cifMatch != null) {
      cif = (cifMatch.group(1) ?? '').replaceAll('-', '');
    } else {
      final cifLabelMatch = RegExp(r'\b(?:C\.?I\.?F\.?|N\.?I\.?F\.?)\s*[:.]?\s*([A-Z]?\d{8}[A-Z]?)\b', caseSensitive: false).firstMatch(headerBlock);
      if (cifLabelMatch != null) {
        cif = (cifLabelMatch.group(1) ?? '').toUpperCase();
      }
    }

    String direccion = '';
    for (final l in headerLines) {
      if (RegExp(r'\b(CTRA|CARRETERA|AVDA|AVENIDA|C\/|CALLE|POLIGONO|POL|KM)\b', caseSensitive: false).hasMatch(l) ||
          (RegExp(r'^[A-ZÁÉÍÓÚÑ\s\.]+,\s*\d+[A-Z]?$', caseSensitive: false).hasMatch(l) &&
              !RegExp(r'^(FACTURA|SIMPL)', caseSensitive: false).hasMatch(l))) {
        direccion = l.replaceAll(RegExp(r'\s+\d{5}\s+.*$'), '').trim();
        break;
      }
    }

    String localidad = '';
    for (final l in headerLines) {
      final cpMatch = RegExp(r'(?:CP\s*[:.]?\s*)?\b(\d{5})[ \t]+([A-ZÁÉÍÓÚÑ]+(?:[ \t]+[A-ZÁÉÍÓÚÑ]+)?)', caseSensitive: false).firstMatch(l);
      if (cpMatch != null) {
        localidad = '${cpMatch.group(1)} ${(cpMatch.group(2) ?? '').trim()}';
        break;
      }
      final cpAfter = RegExp(r'\b([A-ZÁÉÍÓÚÑ]{3,}(?:[ \t]+[A-ZÁÉÍÓÚÑ]+)?)[ \t]+(\d{5})\b', caseSensitive: false).firstMatch(l);
      if (cpAfter != null && !RegExp(r'^(FACTURA|TURNO|PEDIDO|COMERCIO|TERMINAL)', caseSensitive: false).hasMatch(cpAfter.group(1)!)) {
        localidad = '${cpAfter.group(2)} ${(cpAfter.group(1) ?? '').trim()}';
        break;
      }
    }
    if (localidad.isEmpty) {
      for (final l in headerLines) {
        if (RegExp(r'\b(TOTANA|MURCIA|LORCA|CARAVACA|MORATALLA|EL\s+PALMAR)\b', caseSensitive: false).hasMatch(l)) {
          localidad = l.trim();
          break;
        }
      }
    }

    if (nombre.isEmpty && cif.isEmpty && direccion.isEmpty) return null;
    return DetectedStation(
      nombre: nombre.isNotEmpty ? nombre : 'Estación $cif',
      marca: nombre,
      cif: cif,
      direccion: direccion,
      localidad: localidad,
    );
  }

  /// Captura una fotografía del marcador del surtidor
  /// y extrae Litros, Precio/L e Importe Total (incluyendo céntimos/L).
  Future<TicketScanResult?> scanPumpDisplay({ImageSource source = ImageSource.camera}) async {
    final XFile? image = await _picker.pickImage(source: source, imageQuality: 90);
    if (image == null) return null;
    return processPumpDisplayImage(image.path);
  }

  /// Procesa (o reprocesa) una imagen existente del marcador del surtidor.
  Future<TicketScanResult> processPumpDisplayImage(String imagePath) async {
    final inputImage = InputImage.fromFilePath(imagePath);
    final recognizer = TextRecognizer(script: TextRecognitionScript.latin);

    try {
      final RecognizedText recognized = await recognizer.processImage(inputImage);
      final String text = recognized.text.replaceAllMapped(
        RegExp(r'(\d)\s*([,\.])\s*(\d)'),
        (m) => '${m.group(1)}${m.group(2)}${m.group(3)}',
      );

      final numReg = RegExp(r'(\d{1,4}[,\.]\d{1,3})');
      final List<double> rawNums = [];
      for (final m in numReg.allMatches(text)) {
        final v = double.tryParse((m.group(1) ?? '').replaceAll(',', '.'));
        if (v != null && v > 0 && v < 1000) rawNums.add(v);
      }

      final List<double> expanded = List<double>.from(rawNums);
      for (final n in rawNums) {
        if (n >= 75 && n <= 300) {
          expanded.add(double.parse((n / 100).toStringAsFixed(4)));
        }
      }

      double? precioLitro;
      double? importeTotal;
      double? litros;
      double bestScore = -999999;

      final prices = expanded.where((d) => d >= 0.75 && d <= 3.00).toList();
      final others = expanded.where((d) => d > 2.50 && d <= 500.0).toList();

      for (final p in prices) {
        for (final l in others) {
          for (final imp in others) {
            if (l == imp) continue;
            if (p < 1.05 ? imp <= l * 0.5 : imp <= l) continue;
            final diff = (l * p - imp).abs();
            final tol = (imp * 0.015) > 0.12 ? (imp * 0.015) : 0.12;
            if (diff <= tol) {
              final score = 100 - diff * 100;
              if (score > bestScore) {
                bestScore = score;
                precioLitro = p;
                litros = l;
                importeTotal = imp;
              }
            }
          }
        }
      }

      if (importeTotal == null) {
        final sorted = List<double>.from(rawNums)..sort((a, b) => b.compareTo(a));
        for (int i = 0; i < sorted.length; i++) {
          for (int j = i + 1; j < sorted.length; j++) {
            final imp = sorted[i];
            final lit = sorted[j];
            if (lit > 1 && imp > lit) {
              final ratio = imp / lit;
              if (ratio >= 0.75 && ratio <= 3.00) {
                importeTotal = imp;
                litros = lit;
                precioLitro = double.parse(ratio.toStringAsFixed(3));
                break;
              }
            }
          }
          if (importeTotal != null) break;
        }
      }

      bool reliable = false;
      int confPct = 55;
      if (litros != null && precioLitro != null && importeTotal != null && litros! > 0 && precioLitro! > 0) {
        final diff = (litros! * precioLitro! - importeTotal!).abs();
        final tol = (importeTotal! * 0.005) > 0.05 ? (importeTotal! * 0.005) : 0.05;
        if (diff <= tol) {
          reliable = true;
          confPct = diff <= 0.02 ? 98 : 95;
        } else {
          confPct = 75;
        }
      }

      return TicketScanResult(
        litros: litros,
        precioLitro: precioLitro,
        importeTotal: importeTotal,
        imagePath: imagePath,
        rawText: text,
        isReliable: reliable,
        confidencePct: confPct,
      );
    } finally {
      await recognizer.close();
    }
  }

  /// Captura una fotografía del cuentakilómetros (odómetro) del vehículo
  /// y extrae la lectura de kilómetros junto con la ruta de la imagen.
  Future<OdometerScanResult?> scanOdometerWithImage({
    ImageSource source = ImageSource.camera,
    double? minExpectedKm,
  }) async {
    final XFile? image = await _picker.pickImage(source: source, imageQuality: 90);
    if (image == null) return null;
    return processOdometerImage(image.path, minExpectedKm: minExpectedKm);
  }

  /// Procesa (o reprocesa) una imagen existente del cuentakilómetros (odómetro).
  Future<OdometerScanResult> processOdometerImage(String imagePath, {double? minExpectedKm}) async {
    final inputImage = InputImage.fromFilePath(imagePath);
    final recognizer = TextRecognizer(script: TextRecognitionScript.latin);

    try {
      final RecognizedText recognized = await recognizer.processImage(inputImage);
      final String rawText = recognized.text;
      final lines = rawText
          .split(RegExp(r'\r?\n'))
          .map((l) => l.trim())
          .where((l) => l.isNotEmpty)
          .toList();

      final List<Map<String, dynamic>> candidates = [];
      for (final line in lines) {
        final lower = line.toLowerCase();
        // Descartar líneas de velocímetro, parciales (trip), rpm, temperatura o reloj
        if (RegExp(r'(km/h|1/min|rpm|°c|set)').hasMatch(lower)) continue;
        if (RegExp(r'\d{1,2}:\d{2}').hasMatch(line)) continue;

        final hasKmHint = RegExp(r'\b(km|odo|total)\b').hasMatch(lower) && !lower.contains('trip');
        final hasTripHint = lower.contains('trip');

        // Normalizar separadores de miles (201.104 o 201,104) pero no decimales cortos tipo 740.1
        final cleaned = line.replaceAllMapped(RegExp(r'(\d{1,3})[\.,](\d{3})\b'), (m) => '${m.group(1)}${m.group(2)}');
        for (final m in RegExp(r'\b(\d{4,7})\b').allMatches(cleaned)) {
          final rawNum = m.group(1) ?? '';
          // Evitar años 2020..2035 si no van acompañados de hint km
          if (!hasKmHint && RegExp(r'^20[23]\d$').hasMatch(rawNum)) continue;
          // Evitar parte entera de un decimal tipo 740.1
          final endIdx = m.end;
          if (endIdx < cleaned.length && (cleaned[endIdx] == '.' || cleaned[endIdx] == ',')) continue;
          final val = double.tryParse(rawNum);
          if (val == null || val < 100) continue;

          int score = rawNum.length * 10;
          if (hasKmHint) score += 50;
          if (hasTripHint) score -= 40;
          if (minExpectedKm != null && minExpectedKm > 0) {
            if (val >= minExpectedKm && val <= minExpectedKm + 50000) {
              score += 60;
            } else if (val < minExpectedKm) {
              score -= 30;
            }
          }
          candidates.add({'val': val, 'score': score});
        }
      }

      double? km;
      bool reliable = false;
      int confPct = 40;
      if (candidates.isNotEmpty) {
        candidates.sort((a, b) => (b['score'] as int).compareTo(a['score'] as int));
        km = candidates.first['val'] as double;
        final topScore = candidates.first['score'] as int;
        final hasKmOrderOk = minExpectedKm == null || minExpectedKm <= 0 || km >= minExpectedKm;
        if (topScore >= 90 && hasKmOrderOk) {
          reliable = true;
          confPct = 96;
        } else if (hasKmOrderOk) {
          confPct = 80;
        } else {
          confPct = 50;
        }
      }
      return OdometerScanResult(
        km: km,
        imagePath: imagePath,
        rawText: rawText,
        isReliable: reliable,
        confidencePct: confPct,
      );
    } finally {
      await recognizer.close();
    }
  }

  /// Compatibilidad: devuelve solo el número de kilómetros.
  Future<double?> scanOdometer({ImageSource source = ImageSource.camera}) async {
    final res = await scanOdometerWithImage(source: source);
    return res?.km;
  }
}
