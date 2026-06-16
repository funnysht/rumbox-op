<div class="card">
    <h3>Принять готовую продукцию (Сборка)</h3>
    <form action="config.php" method="POST">
        <input type="hidden" name="action" value="produce">
        <label>Сколько Румбоксов полностью собрано?</label>
        <input type="number" name="quantity" min="1" required>
        <button type="submit" class="btn btn-success">Сдано на склад готовой продукции</button>
    </form>
</div>
